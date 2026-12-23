<?php

declare(strict_types=1);

namespace App\Modules\Mail\Sync;

use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailboxFolder;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Mail\Pop3\Pop3Mailbox;
use App\Modules\Mail\Support\FolderCounts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * One run of a POP3 mailbox (Mail, AnnotechERP 40; user, 2026-12-23: the
 * server set as Outlook has it, POP3 on 110). POP3 gives the Inbox only, as
 * numbered mails with a lasting id each (UIDL), so:
 *
 *  - Sent, Deleted Items, Junk and Archive are folders of the ERP's own; a
 *    move, a delete or a read mark stays here, and the server's copy is
 *    never removed (Outlook's "Leave a copy on the server" keeps working).
 *  - Every UIDL taken is written down (mail_pop_uidls), so a mail moved or
 *    deleted here never comes back into the Inbox.
 *  - STAT and the newest UIDL first: nothing new, nothing more is asked.
 *  - New mail (numbers above the newest one taken) every run; the first
 *    run takes the newest `first_batch`; older mail of the history window
 *    comes with the backfill (at night by default), newest first, and stops
 *    at the first mail older than the window — the older numbers are older.
 *
 * POP3 keeps no read marks: a mail that arrived before the account was set
 * up here counts as read (it was read in Outlook), a newer one as unread.
 *
 * Each mail is read whole (RETR) once and kept as the server's keep mode
 * says; under LIST its text and files come again from the server when
 * opened, as with IMAP.
 */
class Pop3Sync
{
    /** The ERP's own folders of a POP3 mailbox: kind → path. */
    public const FOLDERS = ['inbox' => 'INBOX', 'sent' => 'Sent', 'trash' => 'Trash', 'junk' => 'Junk', 'archive' => 'Archive'];

    public function __construct(private readonly MessageStore $store, private readonly ActionPusher $pusher) {}

    /** @return array{new: int, inbox_new: int, removed: int, backfilled: int, downloaded: int, folders: int, pushed: int, errors: array<string, string>, latest: ?MailMessage} */
    public function run(MailAccount $account, bool $backfill, ?float $deadline = null): array
    {
        $deadline ??= microtime(true) + (int) config('webmail.run_budget', 240);
        $report = ['new' => 0, 'inbox_new' => 0, 'removed' => 0, 'backfilled' => 0, 'downloaded' => 0, 'folders' => 0, 'pushed' => 0, 'errors' => [], 'latest' => null];
        $account->loadMissing('host');
        $report['pushed'] = $this->pusher->pushLocal($account)['done'];
        $folders = self::folders($account);
        $report['folders'] = $folders->count();
        $inbox = $folders->get('inbox');

        $pop = new Pop3Mailbox((string) $account->id);
        $pop->open($account->host->incomingFor($account));
        try {
            [$count] = $pop->stat();
            $newest = $count > 0 ? $pop->uidlOf($count) : null;
            $mark = $count.'|'.$newest;
            $since = CarbonImmutable::now('UTC')->subMonths(max(1, (int) $account->history_months))->startOfDay();
            $firstRun = $inbox->last_uid === null;
            $backfillDue = $backfill && ! $inbox->backfill_done;
            $unchanged = ! $firstRun && Cache::get('mail-pop:'.$account->id) === $mark;

            if (! $unchanged || $backfillDue) {
                $this->bringIn($pop, $account, $inbox, $since, $firstRun, $backfillDue, $deadline, $report);
                Cache::put('mail-pop:'.$account->id, $mark, now()->addDay());
            }
            if (microtime(true) < $deadline) {
                $report['downloaded'] += $this->store->downloadQueued($pop, $inbox, $deadline);
            }
            $inbox->forceFill(['server_messages' => $count, 'last_error' => null, 'synced_at' => now()])->save();
            $account->forceFill(['inbox_messages' => $count])->save();
        } finally {
            $pop->close();
        }
        FolderCounts::recount($folders->pluck('id')->all());

        return $report;
    }

    /** @param array<string, mixed> $report */
    private function bringIn(Pop3Mailbox $pop, MailAccount $account, MailboxFolder $inbox, CarbonImmutable $since, bool $firstRun, bool $backfill, float $deadline, array &$report): void
    {
        $server = $pop->uidls();
        $known = DB::table('mail_pop_uidls')->where('mail_account_id', $account->id)->whereIn('uidl', array_values($server))->pluck('uidl')->flip();
        $highest = 0;
        $unknown = [];
        foreach ($server as $number => $uidl) {
            if ($known->has($uidl)) {
                $highest = max($highest, $number);
            } else {
                $unknown[] = $number;
            }
        }
        rsort($unknown);
        $newer = array_values(array_filter($unknown, static fn (int $n): bool => $n > $highest));
        $older = array_values(array_filter($unknown, static fn (int $n): bool => $n < $highest));

        // First time: the newest of the window now, the rest by backfill.
        $todo = $firstRun ? array_slice($newer, 0, max(1, (int) config('webmail.first_batch', 200))) : array_slice($newer, 0, max(1, (int) config('webmail.forward_batch', 500)));
        $reachedOld = $this->take($pop, $account, $inbox, $server, $todo, $unknown, $since, $deadline, $report, ! $firstRun);
        if ($backfill && ! $reachedOld && microtime(true) < $deadline) {
            $left = $firstRun ? array_slice($newer, count($todo)) : $older;
            $reachedOld = $this->take($pop, $account, $inbox, $server, $left, $unknown, $since, $deadline, $report, false, true);
        }

        $stillOlder = DB::table('mail_pop_uidls')->where('mail_account_id', $account->id)->whereIn('uidl', array_values($server))->count() < count($server);
        $inbox->forceFill([
            'last_uid' => $inbox->last_uid ?? 0,
            'backfill_done' => $reachedOld || ! $stillOlder,
            'window_messages' => count($server),
        ])->save();
    }

    /**
     * Takes the given numbers, newest first, while there is time. The first
     * mail older than the window ends it: it and every lower number are
     * written down as OLD.
     *
     * @param  array<int, string>  $server  number → UIDL
     * @param  list<int>  $numbers  descending
     * @param  list<int>  $unknown  every number not taken yet, descending
     * @param  array<string, mixed>  $report
     * @return bool whether a mail older than the window was reached
     */
    private function take(Pop3Mailbox $pop, MailAccount $account, MailboxFolder $inbox, array $server, array $numbers, array $unknown, CarbonImmutable $since, float $deadline, array &$report, bool $arriving, bool $backfilling = false): bool
    {
        foreach ($numbers as $number) {
            if (microtime(true) > $deadline) {
                return false;
            }
            $message = $pop->retrieve($number);
            $date = $message->received() ?? $message->date();
            if ($date !== null && $date->lt($since)) {
                $old = array_values(array_filter($unknown, static fn (int $n): bool => $n <= $number));
                foreach (array_chunk($old, 500) as $chunk) {
                    DB::table('mail_pop_uidls')->insertOrIgnore(array_map(static fn (int $n): array => [
                        'mail_account_id' => $account->id, 'uidl' => $server[$n], 'state' => 'OLD', 'created_at' => now(),
                    ], $chunk));
                }

                return true;
            }
            $uid = (int) DB::table('mail_pop_uidls')->insertGetId(['mail_account_id' => $account->id, 'uidl' => $server[$number], 'state' => 'IN', 'created_at' => now()]);
            $pop->remember($uid, $message);
            try {
                $new = $this->store->import($pop, $account, $inbox, [$uid]);
            } catch (Throwable $e) {
                DB::table('mail_pop_uidls')->where('id', $uid)->delete(); // tried again next run
                throw $e;
            }
            // POP3 has no read marks: what came before the account was set here was read in Outlook.
            if ($account->created_at !== null) {
                MailMessage::query()->where('mail_folder_id', $inbox->id)->where('uid', $uid)->where('received_at', '<', $account->created_at)->update(['is_read' => true]);
            }
            $report['new'] += $new;
            if ($backfilling) {
                $report['backfilled'] += $new;
            }
            if ($arriving && $new > 0) {
                $report['inbox_new'] += $new;
                $report['latest'] ??= MailMessage::query()->where('mail_folder_id', $inbox->id)->where('uid', $uid)->first(['from_name', 'from_email', 'subject']);
            }
        }

        return false;
    }

    /**
     * The mailbox's folders, made the first time: Inbox (the server's), and
     * Sent, Deleted Items, Junk and Archive of the ERP's own.
     *
     * @return Collection<string, MailboxFolder> by kind
     */
    public static function folders(MailAccount $account): Collection
    {
        // A plain collection: an Eloquent one's only() picks by primary key, not by these keys.
        $have = MailboxFolder::query()->where('mail_account_id', $account->id)->get()->keyBy('kind')->toBase();
        foreach (self::FOLDERS as $kind => $path) {
            if ($have->has($kind)) {
                continue;
            }
            $folder = MailboxFolder::query()->firstOrCreate(
                ['mail_account_id' => $account->id, 'path' => $path],
                ['company_id' => $account->company_id, 'name' => $kind === 'inbox' ? 'Inbox' : $path, 'delimiter' => null, 'kind' => $kind, 'selectable' => true, 'sort' => MailboxFolder::SORT[$kind] ?? 70],
            );
            $have->put($kind, $folder);
        }

        return $have->only(array_keys(self::FOLDERS));
    }

    /**
     * A copy made here — a sent mail of a POP3 mailbox, which the server's
     * POP3 cannot take — into the ERP's own Sent, kept whole with its files,
     * already read.
     */
    public function keepSent(MailAccount $account, string $raw): bool
    {
        $sent = self::folders($account)->get('sent');
        $uid = (int) DB::table('mail_pop_uidls')->insertGetId(['mail_account_id' => $account->id, 'uidl' => 'local:'.Str::ulid(), 'state' => 'LOCAL', 'created_at' => now()]);
        $copy = Pop3Mailbox::offline([$uid => $raw]);
        if ($this->store->import($copy, $account, $sent, [$uid], true) === 0) {
            return false;
        }
        $message = MailMessage::query()->where('mail_folder_id', $sent->id)->where('uid', $uid)->with('attachments')->first();
        $message?->forceFill(['is_read' => true])->save();
        foreach ($message?->attachments ?? [] as $attachment) {
            $attachment->setRelation('message', $message);
            $this->store->download($copy, $attachment);
        }
        FolderCounts::recount([$sent->id]);

        return true;
    }
}
