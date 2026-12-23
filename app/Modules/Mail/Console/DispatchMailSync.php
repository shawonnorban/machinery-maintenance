<?php

declare(strict_types=1);

namespace App\Modules\Mail\Console;

use App\Modules\Mail\Jobs\SendMail;
use App\Modules\Mail\Jobs\SyncMailbox;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailOutgoing;
use App\Modules\Platform\Support\LicensedModules;
use App\Shared\Scopes\TenantScope;
use Illuminate\Console\Command;

/**
 * Every minute (Mail, AnnotechERP 40, step 2): puts each mailbox whose sync is
 * due on the mail queue. Due = active, sync on, its company has Mail, its
 * server's certificate is approved or trusted, or it has none (security
 * "None", as Outlook has it) (300 refused logins a minute
 * help nobody), and its next time has come. A run stuck for 20 minutes counts
 * as ended.
 */
class DispatchMailSync extends Command
{
    protected $signature = 'mail:dispatch {--limit=100 : at most this many mailboxes a minute}';

    protected $description = 'Queue the mailbox syncs that are due (Mail module).';

    public function handle(): int
    {
        $now = now();
        $rows = MailAccount::withoutGlobalScope(TenantScope::class)
            ->join('mail_hosts as h', 'h.id', '=', 'mail_accounts.mail_host_id')
            ->whereNotNull('mail_accounts.user_id') // an account waiting for its person brings no mail in
            ->where('mail_accounts.active', true)->where('mail_accounts.sync_enabled', true)->where('h.active', true)
            ->where(fn ($q) => $q->whereNotNull('h.imap_fingerprint')->orWhereRaw("(h.imap_certificate->>'trusted')::boolean is true")->orWhere('h.imap_encryption', 'none'))
            ->where(fn ($q) => $q->whereNull('mail_accounts.next_sync_at')->orWhere('mail_accounts.next_sync_at', '<=', $now))
            ->where(fn ($q) => $q->whereNotIn('mail_accounts.sync_state', ['QUEUED', 'RUNNING'])
                ->orWhere('mail_accounts.updated_at', '<', $now->copy()->subMinutes(20)))
            ->orderByRaw('mail_accounts.next_sync_at nulls first')
            ->limit(max(1, (int) $this->option('limit')))
            ->get(['mail_accounts.id', 'mail_accounts.company_id']);

        $queued = 0;
        foreach ($rows as $row) {
            if (! LicensedModules::isEnabled($row->company_id, 'MAIL')) {
                continue;
            }
            MailAccount::withoutGlobalScope(TenantScope::class)->whereKey($row->id)->update(['sync_state' => 'QUEUED', 'updated_at' => $now]);
            SyncMailbox::dispatch($row->id, $row->company_id);
            $queued++;
        }
        // Mail waiting to be tried again (its delayed job may have been lost with a restart).
        $resend = MailOutgoing::withoutGlobalScope(TenantScope::class)->where('status', 'QUEUED')
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now))
            ->where('updated_at', '<', $now->copy()->subMinute())->limit(100)->get(['id', 'company_id']);
        foreach ($resend as $row) {
            SendMail::dispatch($row->id, $row->company_id);
        }

        if ($queued > 0 || $this->getOutput()->isVerbose()) {
            $this->info("Queued {$queued} mailbox sync(s).");
        }

        return self::SUCCESS;
    }
}
