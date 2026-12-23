<?php

declare(strict_types=1);

namespace App\Modules\Mail\Jobs;

use App\Modules\Mail\Events\MailEvent;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Support\MailConnectionFailed;
use App\Modules\Mail\Support\MailStorage;
use App\Modules\Mail\Sync\MailboxSync;
use App\Shared\Scopes\TenantScope;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One sync run of one mailbox, on the mail queue (Mail, AnnotechERP 40, step 2).
 *
 * One run at a time per mailbox (a lock), never retried by the queue — the
 * next due time is the retry: soon when someone has the mailbox open, later
 * when not, and backing off 1 → 2 → 5 → 15 → 30 → 60 minutes while it fails,
 * so a wrong password or an unapproved certificate does not knock on the
 * server every minute.
 */
class SyncMailbox implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    private const BACKOFF = [1, 2, 5, 15, 30, 60];

    public function __construct(
        public readonly string $accountId,
        public readonly string $companyId,
        public readonly bool $backfillNow = false,
        public readonly bool $waitForLock = false,
    ) {
        $this->onConnection(config('webmail.connection'));
        $this->onQueue(config('webmail.queue'));
    }

    public function handle(TenantContext $context, MailboxSync $sync): void
    {
        $context->forget();
        $context->set($this->companyId);
        $account = MailAccount::query()->with('host')->find($this->accountId);
        if ($account === null || ! $account->active || ! $account->sync_enabled) {
            return;
        }

        $lock = Cache::lock('mail-sync:'.$account->id, $this->timeout + 60);
        // A run asked for by a move or a send waits a little for the push or the send that holds the lock.
        if (! ($this->waitForLock ? $lock->block(30) : $lock->get())) {
            return; // another run of this mailbox is going on
        }
        $started = microtime(true);
        $account->forceFill(['sync_state' => 'RUNNING', 'last_sync_at' => now()])->save();
        try {
            $report = $sync->run($account, $this->backfillNow || self::backfillHour());
            $account->forceFill([
                'sync_state' => 'IDLE', 'last_sync_ok_at' => now(), 'last_sync_ms' => (int) ((microtime(true) - $started) * 1000),
                'last_sync_new' => $report['new'], 'fail_count' => 0, 'next_sync_at' => now()->addMinutes(self::interval($account)),
                'sync_error' => $report['errors'] === [] ? null : mb_substr(collect($report['errors'])->map(fn ($e, $f) => "{$f}: {$e}")->implode("\n"), 0, 4000),
                'status' => 'OK', 'last_error' => null,
            ])->save();
            $this->tell($account, $report);
            if ($report['downloaded'] > 0) {
                MailStorage::usedBytes((string) $account->company_id, fresh: true);
                MailStorage::check((string) $account->company_id); // the admins hear once when the limit is reached
            }
        } catch (Throwable $e) {
            $fails = $account->fail_count + 1;
            $status = $e instanceof MailConnectionFailed ? strtoupper($e->reason) : $account->status;
            $account->forceFill([
                'sync_state' => 'ERROR', 'fail_count' => $fails, 'sync_error' => mb_substr($e->getMessage(), 0, 4000),
                'last_sync_ms' => (int) ((microtime(true) - $started) * 1000), 'status' => $status,
                'next_sync_at' => now()->addMinutes(self::BACKOFF[min($fails, count(self::BACKOFF)) - 1]),
            ])->save();
            if (! $e instanceof MailConnectionFailed) {
                Log::warning('Mail sync failed', ['mailbox' => $account->email, 'error' => $e->getMessage()]);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * A run now, after a mail was moved or deleted on the server, or sent and
     * copied to Sent: Deleted Items and Sent Items show it at once, not at
     * the next minute's run (user, 2026-12-21: "মেইল ডিলিট করলে তা ডিলিট
     * ফোল্ডারে দেখায় না").
     */
    public static function soon(MailAccount $account): void
    {
        if (! $account->active || ! $account->sync_enabled) {
            return;
        }
        $account->forceFill(['next_sync_at' => now()])->save();
        self::dispatch($account->id, (string) $account->company_id, false, true);
    }

    /** Tells an open mail screen that something moved or went, so it shows it now (a POP3 mailbox's move is made here, with no run). */
    public static function changed(MailAccount $account): void
    {
        if ($account->user_id === null) {
            return;
        }
        try {
            event(new MailEvent((string) $account->user_id, 'changed', ['account_id' => $account->id, 'email' => $account->email, 'count' => 0, 'from' => null, 'subject' => null]));
        } catch (Throwable) {
            // The screen also polls.
        }
    }

    /**
     * One event to the person whose account it is, per run (plan 40/01 §3.5):
     * "new" with the count and the newest mail for the toast, or "changed"
     * when only something moved or went, so an open mail screen refreshes.
     *
     * @param  array<string, mixed>  $report
     */
    private function tell(MailAccount $account, array $report): void
    {
        if ($report['inbox_new'] === 0 && $report['new'] === 0 && $report['removed'] === 0 && $report['pushed'] === 0) {
            return;
        }
        $kind = $report['inbox_new'] > 0 ? 'new' : 'changed';
        $latest = $report['latest'];
        $data = ['account_id' => $account->id, 'email' => $account->email, 'count' => $report['inbox_new'],
            'from' => $latest?->from_name ?: $latest?->from_email, 'subject' => $latest?->subject];
        if ($account->user_id === null) {
            return;
        }
        try {
            event(new MailEvent((string) $account->user_id, $kind, $data));
        } catch (Throwable) {
            // A websocket hiccup must not fail the sync; the screen also polls.
        }
    }

    /** Someone had the mailbox open in the last half hour: often; nobody: now and then. */
    public static function interval(MailAccount $account): int
    {
        $open = $account->opened_at !== null && $account->opened_at->gt(now()->subMinutes(30));

        return max(1, (int) config($open ? 'webmail.interval_open' : 'webmail.interval_idle', 10));
    }

    /** Older mail comes in at night unless set to always (plan 40/01, 300+ mailboxes). */
    public static function backfillHour(): bool
    {
        if (config('webmail.backfill') === 'always') {
            return true;
        }
        $hour = (int) now('Asia/Dhaka')->format('G');

        return $hour >= 22 || $hour < 6;
    }

    public function failed(Throwable $e): void
    {
        MailAccount::withoutGlobalScope(TenantScope::class)->whereKey($this->accountId)
            ->update(['sync_state' => 'ERROR', 'sync_error' => mb_substr($e->getMessage(), 0, 4000), 'next_sync_at' => now()->addMinutes(5)]);
    }
}
