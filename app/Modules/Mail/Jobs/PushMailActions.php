<?php

declare(strict_types=1);

namespace App\Modules\Mail\Jobs;

use App\Modules\Mail\Imap\ImapConnection;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailPendingAction;
use App\Modules\Mail\Support\FolderCounts;
use App\Modules\Mail\Sync\ActionPusher;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Takes a person's clicks on the mail screen (read, flag, move, delete) to
 * the server at once, on the mail queue (Mail, AnnotechERP 40, step 3).
 * Shares the mailbox's sync lock: if a sync is on, it waits a little, and
 * failing that the sync run sends them itself first thing.
 */
class PushMailActions implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public readonly string $accountId, public readonly string $companyId)
    {
        $this->onConnection(config('webmail.connection'));
        $this->onQueue(config('webmail.queue'));
    }

    public function handle(TenantContext $context, ActionPusher $pusher): void
    {
        $context->forget();
        $context->set($this->companyId);
        $account = MailAccount::query()->with('host')->find($this->accountId);
        if ($account === null || ! MailPendingAction::query()->where('mail_account_id', $account->id)->exists()) {
            return;
        }
        $lock = Cache::lock('mail-sync:'.$account->id, 960);
        if (! $lock->block(20)) {
            return; // a long sync is on; it sends these first when it next runs
        }
        if ($account->host?->isPop3()) {
            // POP3: nothing goes to the server; the move or delete is made here at once.
            try {
                $done = $pusher->pushLocal($account);
                FolderCounts::recount($done['folders']);
            } finally {
                $lock->release();
            }
            if ($done['done'] > 0) {
                SyncMailbox::changed($account);
            }

            return;
        }
        $imap = new ImapConnection;
        $moved = false;
        try {
            $imap->open($account->host->incomingFor($account));
            $folders = MailPendingAction::query()->where('mail_account_id', $account->id)->pluck('mail_folder_id')->unique();
            $moved = MailPendingAction::query()->where('mail_account_id', $account->id)->whereIn('action', ['MOVE', 'DELETE'])->exists();
            $pusher->push($imap, $account);
            FolderCounts::recount($folders);
        } catch (Throwable) {
            // Left pending: the next sync run tries again.
        } finally {
            $imap->close();
            $lock->release();
        }
        if ($moved) {
            SyncMailbox::soon($account); // the moved mail shows in its new folder (Deleted Items) now
        }
    }
}
