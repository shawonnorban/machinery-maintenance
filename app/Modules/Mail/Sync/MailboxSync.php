<?php

declare(strict_types=1);

namespace App\Modules\Mail\Sync;

use App\Modules\Mail\Adapters\ImapAdapter;
use App\Modules\Mail\Imap\ImapConnection;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailboxFolder;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Mail\Models\MailPendingAction;
use App\Modules\Mail\Support\FolderCounts;
use App\Modules\Mail\Support\MailAdapters;
use App\Modules\Mail\Support\MailFolder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One run of one mailbox (Mail, AnnotechERP 40, step 2; plan 40/01 §3.1, §3.4):
 *
 *  1. The server's folders, matched to ours (a folder gone there goes here).
 *  2. Per folder, STATUS first: when UIDNEXT has not moved and the hourly
 *     check is not due, only the cheap flag look runs.
 *  3. A changed UIDVALIDITY renumbered the folder: start it again.
 *  4. First time: the newest `first_batch` mails of the history window now;
 *     older ones are the backfill's. After that: only UIDs above the last one
 *     (`forward_batch` a run — the rest next run).
 *  5. Flags and removals: every run on the newest `flag_window` mails,
 *     hourly on the whole folder — whatever Outlook did shows here.
 *  6. Backfill (when allowed: at night by default): down from the lowest UID
 *     brought in, newest first, while the run's time lasts.
 *  7. Queued attachments to disk while the run's time lasts.
 *
 * Read-only: folders are EXAMINEd and bodies fetched with BODY.PEEK, so
 * nothing is marked read on the server by sync.
 */
class MailboxSync
{
    public function __construct(private readonly MailAdapters $adapters, private readonly MessageStore $store, private readonly ActionPusher $pusher, private readonly Pop3Sync $pop3) {}

    /** @return array{new: int, inbox_new: int, removed: int, backfilled: int, downloaded: int, folders: int, pushed: int, errors: array<string, string>, latest: ?MailMessage} */
    public function run(MailAccount $account, bool $backfill, ?float $deadline = null): array
    {
        $account->loadMissing('host');
        if ($account->host?->isPop3()) {
            return $this->pop3->run($account, $backfill, $deadline); // the Inbox only; folders are the ERP's own
        }
        $deadline ??= microtime(true) + (int) config('webmail.run_budget', 240);
        $report = ['new' => 0, 'inbox_new' => 0, 'removed' => 0, 'backfilled' => 0, 'downloaded' => 0, 'folders' => 0, 'pushed' => 0, 'errors' => [], 'latest' => null];
        $account->loadMissing('host');
        /** @var ImapAdapter $adapter */
        $adapter = $this->adapters->for('imap');
        $adapter->connect($account->host->incomingFor($account));
        try {
            $imap = $adapter->connection();
            // What people did here goes first, so this run's flag look does not undo it.
            $report['pushed'] = $this->pusher->push($imap, $account);
            $serverFolders = $adapter->folders();
            // A mailbox only ever read over POP3 has no Sent or Trash: made once, then listed again.
            if ($this->makesFolders($account) && $adapter->ensureFolders($serverFolders) !== []) {
                $serverFolders = $adapter->folders();
            }
            $folders = $this->matchFolders($account, $serverFolders);
            $since = CarbonImmutable::now('UTC')->subMonths(max(1, (int) $account->history_months))->startOfDay();

            foreach ($folders as $folder) {
                if (! $folder->selectable) {
                    continue;
                }
                $report['folders']++;
                try {
                    $this->folder($imap, $adapter, $account, $folder, $since, $backfill, $deadline, $report);
                    $folder->forceFill(['last_error' => null, 'synced_at' => now()])->save();
                } catch (Throwable $e) {
                    $report['errors'][$folder->name] = $e->getMessage();
                    $folder->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 2000)])->save();
                    if (! $imap->isOpen()) {
                        throw $e; // the connection itself is gone: the run fails
                    }
                }
                $this->recount($folder);
            }
            $inbox = $folders->firstWhere('kind', 'inbox');
            if ($inbox !== null) {
                $account->forceFill(['inbox_messages' => $inbox->server_messages])->save();
            }
        } finally {
            $adapter->disconnect();
        }

        return $report;
    }

    /** Tried at most once a day an account, so a server that refuses CREATE is not asked every minute. */
    private function makesFolders(MailAccount $account): bool
    {
        return Cache::add('mail-make-folders:'.$account->id, 1, now()->addDay());
    }

    /**
     * @param  list<MailFolder>  $serverFolders
     * @return Collection<int, MailboxFolder>
     */
    private function matchFolders(MailAccount $account, array $serverFolders): Collection
    {
        $local = MailboxFolder::query()->where('mail_account_id', $account->id)->get()->keyBy('path');
        $seen = [];
        foreach ($serverFolders as $f) {
            $seen[$f->path] = true;
            $row = $local->get($f->path) ?? new MailboxFolder(['company_id' => $account->company_id, 'mail_account_id' => $account->id, 'path' => $f->path]);
            $row->fill(['name' => $f->name, 'delimiter' => $f->delimiter, 'kind' => $f->kind, 'selectable' => $f->selectable, 'sort' => MailboxFolder::SORT[$f->kind] ?? 70])->save();
            $local->put($f->path, $row);
        }
        foreach ($local as $path => $row) {
            if (! isset($seen[$path])) {
                $this->store->forget(MailMessage::query()->where('mail_folder_id', $row->id)->get(['id', 'html_file']));
                $row->delete();
                $local->forget($path);
            }
        }

        return $local->values()->sortBy([['sort', 'asc'], ['name', 'asc']])->values();
    }

    /** @param array<string, mixed> $report */
    private function folder(ImapConnection $imap, ImapAdapter $adapter, MailAccount $account, MailboxFolder $folder, CarbonImmutable $since, bool $backfill, float $deadline, array &$report): void
    {
        $status = $adapter->status($folder->path);
        if ($folder->uid_validity !== null && $status->uidValidity !== null && $status->uidValidity !== $folder->uid_validity) {
            // The server renumbered the folder: what we hold no longer matches its UIDs.
            $this->store->forget(MailMessage::query()->where('mail_folder_id', $folder->id)->get(['id', 'html_file']));
            $folder->forceFill(['last_uid' => null, 'backfill_uid' => null, 'backfill_done' => false, 'window_messages' => null])->save();
        }
        $folder->forceFill([
            'uid_validity' => $status->uidValidity, 'uid_next' => $status->uidNext,
            'server_messages' => $status->messages, 'server_unseen' => $status->unseen ?? 0,
        ])->save();

        $hourly = $folder->reconciled_at === null || $folder->reconciled_at->lt(now()->subHour());
        $moved = $folder->last_uid === null || $status->uidNext === null || $status->uidNext - 1 > $folder->last_uid;
        // Without CONDSTORE a flag change (read in Outlook) shows nowhere in STATUS: look every quarter hour.
        $flagsDue = $hourly || $folder->flags_checked_at === null || $folder->flags_checked_at->lt(now()->subMinutes(15));
        $backfillDue = $backfill && ! $folder->backfill_done && $folder->backfill_uid !== null;
        $haveLocal = $folder->last_uid !== null;
        if (! $moved && ! $flagsDue && ! $backfillDue && ! $this->hasQueued($folder)) {
            return; // nothing new: the cheapest run, one STATUS
        }

        $imap->command('EXAMINE '.$imap->quote($folder->path));
        $sinceText = $since->format('j-M-Y');

        if (! $haveLocal) {
            // First time: the newest of the history window now, the rest by backfill.
            $uids = $this->search($imap, 'SINCE '.$sinceText);
            $take = array_slice($uids, -max(1, (int) config('webmail.first_batch', 200)));
            $new = $this->store->import($imap, $account, $folder, $take);
            $report['new'] += $new;
            $folder->forceFill([
                'last_uid' => $uids === [] ? max(0, (int) ($status->uidNext ?? 1) - 1) : max($uids),
                'backfill_uid' => $take === [] ? null : min($take),
                'backfill_done' => count($uids) <= count($take),
                'window_messages' => count($uids),
            ])->save();
        } elseif ($moved) {
            $uids = array_values(array_filter($this->search($imap, 'UID '.($folder->last_uid + 1).':*'), fn (int $u): bool => $u > $folder->last_uid));
            $take = array_slice($uids, 0, max(1, (int) config('webmail.forward_batch', 500)));
            if ($take !== []) {
                $new = $this->store->import($imap, $account, $folder, $take);
                $report['new'] += $new;
                if ($folder->kind === 'inbox' && $new > 0) {
                    $report['inbox_new'] += $new;
                    $report['latest'] = MailMessage::query()->where('mail_folder_id', $folder->id)->orderByDesc('uid')->first(['from_name', 'from_email', 'subject']);
                }
                $folder->forceFill(['last_uid' => max($take)])->save();
            }
        }

        if ($moved || $flagsDue) {
            $report['removed'] += $this->flagsAndRemovals($imap, $folder, $hourly);
        }

        if ($backfill && ! $folder->backfill_done && $folder->backfill_uid !== null && microtime(true) < $deadline) {
            $report['backfilled'] += $this->backfill($imap, $account, $folder, $sinceText, $deadline);
        }
        if (microtime(true) < $deadline) {
            $report['downloaded'] += $this->store->downloadQueued($imap, $folder, $deadline);
        }
    }

    /** Flags of the newest mails every run, of all hourly; a UID the server no longer has goes here too. */
    private function flagsAndRemovals(ImapConnection $imap, MailboxFolder $folder, bool $hourly): int
    {
        if ($folder->last_uid === null || $folder->last_uid < 1) {
            return 0;
        }
        $window = max(1, (int) config('webmail.flag_window', 500));
        $from = $hourly ? 1 : (int) (MailMessage::query()->where('mail_folder_id', $folder->id)->orderByDesc('uid')->skip($window - 1)->value('uid')
            ?? MailMessage::query()->where('mail_folder_id', $folder->id)->min('uid') ?? $folder->last_uid);
        $server = $this->store->flags($imap, $from.':'.$folder->last_uid);
        // A mail whose click here has not reached the server yet keeps what the person did.
        $waiting = MailPendingAction::query()->where('mail_folder_id', $folder->id)->pluck('uid')->flip();

        $removed = 0;
        MailMessage::query()->where('mail_folder_id', $folder->id)->where('uid', '>=', $from)->where('uid', '<=', $folder->last_uid)
            ->whereNotIn('uid', $waiting->keys())
            ->select(['id', 'uid', 'is_read', 'is_flagged', 'is_answered', 'is_draft', 'html_file'])
            ->chunkById(1000, function ($rows) use ($server, &$removed): void {
                $gone = collect();
                foreach ($rows as $row) {
                    $now = $server[$row->uid] ?? null;
                    if ($now === null) {
                        $gone->push($row);

                        continue;
                    }
                    [$seen, $flagged, $answered, $draft] = $now;
                    if ($row->is_read !== $seen || $row->is_flagged !== $flagged || $row->is_answered !== $answered || $row->is_draft !== $draft) {
                        MailMessage::query()->whereKey($row->id)->update(['is_read' => $seen, 'is_flagged' => $flagged, 'is_answered' => $answered, 'is_draft' => $draft, 'updated_at' => now()]);
                    }
                }
                $removed += $this->store->forget($gone);
            });

        $folder->forceFill(['flags_checked_at' => now()] + ($hourly ? ['reconciled_at' => now()] : []))->save();

        return $removed;
    }

    /** Older mail of the history window, newest first, batch by batch while there is time. */
    private function backfill(ImapConnection $imap, MailAccount $account, MailboxFolder $folder, string $sinceText, float $deadline): int
    {
        $total = 0;
        $batch = max(1, (int) config('webmail.backfill_batch', 200));
        while (microtime(true) < $deadline && ! $folder->backfill_done && $folder->backfill_uid > 1) {
            $older = $this->search($imap, 'UID 1:'.($folder->backfill_uid - 1).' SINCE '.$sinceText);
            $older = array_values(array_filter($older, fn (int $u): bool => $u < $folder->backfill_uid));
            if ($older === []) {
                $folder->forceFill(['backfill_done' => true])->save();
                break;
            }
            $take = array_slice($older, -$batch);
            $total += $this->store->import($imap, $account, $folder, $take);
            $folder->forceFill(['backfill_uid' => min($take), 'backfill_done' => count($older) <= count($take)])->save();
        }

        return $total;
    }

    /** @return list<int> ascending */
    private function search(ImapConnection $imap, string $criteria): array
    {
        $out = [];
        foreach ($imap->command('UID SEARCH '.$criteria) as $values) {
            if (strtoupper((string) ($values[0] ?? '')) === 'SEARCH') {
                foreach (array_slice($values, 1) as $uid) {
                    if (is_numeric($uid)) {
                        $out[] = (int) $uid;
                    }
                }
            }
        }
        sort($out);

        return array_values(array_unique($out));
    }

    private function hasQueued(MailboxFolder $folder): bool
    {
        return DB::table('mail_attachments as a')->join('mail_messages as m', 'm.id', '=', 'a.mail_message_id')
            ->where('m.mail_folder_id', $folder->id)->where('a.state', 'QUEUED')->exists();
    }

    private function recount(MailboxFolder $folder): void
    {
        FolderCounts::recount([$folder->id]);
        $folder->refresh();
    }
}
