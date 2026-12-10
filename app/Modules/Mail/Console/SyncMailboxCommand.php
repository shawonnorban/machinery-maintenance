<?php

declare(strict_types=1);

namespace App\Modules\Mail\Console;

use App\Modules\Mail\Jobs\SyncMailbox;
use App\Modules\Mail\Models\MailAccount;
use App\Shared\Scopes\TenantScope;
use Illuminate\Console\Command;

/**
 * One mailbox's sync by hand (Mail, AnnotechERP 40, step 2): in this process
 * with --now (to watch it on a trial), else on the mail queue; --backfill
 * brings older mail in now instead of waiting for the night.
 */
class SyncMailboxCommand extends Command
{
    protected $signature = 'mail:sync {email : the mailbox address} {--now : run here instead of on the queue} {--backfill : bring older mail in now}';

    protected $description = 'Sync one mailbox now (Mail module).';

    public function handle(): int
    {
        $accounts = MailAccount::withoutGlobalScope(TenantScope::class)->where('email', strtolower((string) $this->argument('email')))->get(['id', 'company_id', 'email']);
        if ($accounts->isEmpty()) {
            $this->error('No such mailbox.');

            return self::FAILURE;
        }
        foreach ($accounts as $account) {
            $job = new SyncMailbox($account->id, $account->company_id, (bool) $this->option('backfill'));
            if ($this->option('now')) {
                app()->call([$job, 'handle']);
                $fresh = MailAccount::withoutGlobalScope(TenantScope::class)->find($account->id);
                $this->line(sprintf('%s: %s, %d new, %d ms%s', $account->email, $fresh->sync_state, (int) $fresh->last_sync_new, (int) $fresh->last_sync_ms,
                    $fresh->sync_error ? "\n".$fresh->sync_error : ''));
            } else {
                dispatch($job);
                $this->line($account->email.': queued.');
            }
        }

        return self::SUCCESS;
    }
}
