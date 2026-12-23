<?php

declare(strict_types=1);

namespace App\Modules\Mail\Resources;

use App\Modules\Erp\Support\ResourceDefinition;
use App\Modules\Mail\Models\MailboxFolder;
use App\Modules\Mail\Models\MailHost;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Mail\Models\MailPendingAction;
use App\Modules\Mail\Sync\MessageStore;
use App\Modules\Mail\Support\MailServer;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Mail → Setup → Mail Server (AnnotechERP 40, step 1): the company's server,
 * its incoming (POP3 or IMAP, Outlook's "Account Type") and SMTP ends and
 * the Dovecot master user. The New form starts as Norban's Outlook is set
 * (user, 2026-12-23): POP3 110 and SMTP 25, security None, which is
 * allowed now and shown as PLAIN. Changing POP3 ↔ IMAP starts its
 * mailboxes again from the server. The master password is
 * written, never read back; left blank on an edit it stays. Moving an end to
 * another host, port or encryption forgets that end's approved certificate —
 * the new one is approved again on Test connection.
 */
class MailHostResource extends ResourceDefinition
{
    public function key(): string
    {
        return 'mail-servers';
    }

    public function model(): string
    {
        return MailHost::class;
    }

    public function viewPermission(): string
    {
        return 'mail.accounts.manage';
    }

    public function columns(): array
    {
        return ['name', 'imap_host', 'imap_port', 'imap_encryption', 'smtp_host', 'smtp_port', 'smtp_encryption', 'auth_mode', 'master_user', 'master_separator',
            'imap_fingerprint', 'smtp_fingerprint', 'imap_certificate', 'smtp_certificate', 'imap_capabilities', 'smtp_capabilities', 'smtp_size_limit', 'active', 'remarks',
            'footer_enabled', 'footer_text', 'link_over_mb', 'keep_mode', 'incoming_protocol'];
    }

    public function booleans(): array
    {
        return ['active', 'footer_enabled'];
    }

    public function defaults(): array
    {
        return ['incoming_protocol' => 'imap', 'imap_port' => 993, 'imap_encryption' => 'ssl', 'smtp_port' => 587, 'smtp_encryption' => 'starttls', 'auth_mode' => 'MASTER', 'master_separator' => '*', 'active' => true, 'footer_enabled' => true, 'link_over_mb' => 20, 'keep_mode' => 'LIST'];
    }

    public function query(): Builder
    {
        return MailHost::query()->withCount('accounts')->orderBy('name');
    }

    public function present(Model $row): array
    {
        /** @var MailHost $row */
        $out = parent::present($row);

        return $out + [
            'has_master_password' => filled($row->getRawOriginal('master_password')),
            'mailboxes' => (int) ($row->accounts_count ?? $row->accounts()->count()),
            'probed_at' => $row->probed_at?->toIso8601String(),
            'trusted_at' => $row->trusted_at?->toIso8601String(),
            'certificate_state' => self::certificateState($row),
        ];
    }

    /** APPROVED (pinned), TRUSTED (signed properly, no pin needed), PENDING (seen, not approved), UNKNOWN (not tested yet) or PLAIN (security None). */
    public static function certificateState(MailHost $host): string
    {
        if ($host->imap_encryption === 'none') {
            return 'PLAIN'; // "None", as Outlook has it: no certificate to approve
        }
        $cert = $host->imap_certificate;
        if ($cert === null) {
            return 'UNKNOWN';
        }
        if ($host->imap_fingerprint !== null && $host->imap_fingerprint === ($cert['fingerprint'] ?? null)) {
            return 'APPROVED';
        }

        return ($cert['trusted'] ?? false) ? 'TRUSTED' : 'PENDING';
    }

    public function rules(?Model $row): array
    {
        $req = $row ? 'sometimes' : 'required';
        $company = app(TenantContext::class)->companyId();

        return [
            'incoming_protocol' => ['sometimes', Rule::in(MailHost::PROTOCOLS)], // left out: IMAP, as before
            'name' => [$req, 'string', 'max:120', Rule::unique('mail_hosts', 'name')->where('company_id', $company)->ignore($row?->getKey())],
            'imap_host' => [$req, 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'imap_port' => [$req, 'integer', 'between:1,65535'],
            'imap_encryption' => [$req, Rule::in(MailServer::ENCRYPTIONS)],
            'smtp_host' => [$req, 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'smtp_port' => [$req, 'integer', 'between:1,65535'],
            'smtp_encryption' => [$req, Rule::in(MailServer::ENCRYPTIONS)],
            'auth_mode' => [$req, Rule::in(MailHost::AUTH_MODES)],
            'master_user' => ['nullable', 'string', 'max:255'],
            'master_password' => ['nullable', 'string', 'max:255'],
            'master_separator' => ['sometimes', 'string', Rule::in(['*', '%', ':', '!'])],
            'active' => ['sometimes', 'boolean'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'footer_enabled' => ['sometimes', 'boolean'],
            'footer_text' => ['nullable', 'string', 'max:200'],
            'link_over_mb' => ['sometimes', 'integer', 'between:1,150'],
            'keep_mode' => ['sometimes', Rule::in(MailHost::KEEP_MODES)],
        ];
    }

    public function messages(): array
    {
        return ['imap_host.regex' => __('mail.v.host'), 'smtp_host.regex' => __('mail.v.host')];
    }

    public function beforeSave(array $data, ?Model $row): array
    {
        /** @var MailHost|null $row */
        foreach (['imap_host', 'smtp_host'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = strtolower(trim((string) $data[$key]));
            }
        }
        if (array_key_exists('master_password', $data) && blank($data['master_password'])) {
            unset($data['master_password']); // blank on an edit keeps the stored one
        }

        $mode = $data['auth_mode'] ?? $row?->auth_mode ?? 'MASTER';
        if ($mode === 'MASTER') {
            $user = $data['master_user'] ?? $row?->master_user;
            $hasPassword = isset($data['master_password']) || filled($row?->getRawOriginal('master_password'));
            if (blank($user) || ! $hasPassword) {
                throw ValidationException::withMessages(['master_user' => __('mail.v.master_needed')]);
            }
        }

        // A changed end shows another certificate: approve it again.
        foreach (['imap', 'smtp'] as $end) {
            $moved = $row !== null && collect(["{$end}_host", "{$end}_port", "{$end}_encryption"])
                ->contains(fn (string $k): bool => array_key_exists($k, $data) && (string) $data[$k] !== (string) $row->getAttribute($k));
            if ($moved) {
                $data["{$end}_fingerprint"] = null;
                $data["{$end}_certificate"] = null;
                $data['trusted_at'] = null;
            }
        }
        // POP3 ↔ IMAP: the mailboxes start again from the server; what was brought in the other way does not fit.
        $this->restart = $row !== null && isset($data['incoming_protocol']) && $data['incoming_protocol'] !== ($row->incoming_protocol ?? 'imap');
        if ($row === null) {
            $data['created_by'] = $this->actingUserId();
        }

        return $data;
    }

    private bool $restart = false;

    public function afterSave(Model $row, bool $created): void
    {
        /** @var MailHost $row */
        if (! $this->restart) {
            return;
        }
        $this->restart = false;
        $store = app(MessageStore::class);
        foreach ($row->accounts()->get() as $account) {
            MailMessage::query()->where('mail_account_id', $account->id)->select(['id', 'html_file'])
                ->chunkById(500, fn ($messages) => $store->forget($messages));
            MailPendingAction::query()->where('mail_account_id', $account->id)->delete();
            MailboxFolder::query()->where('mail_account_id', $account->id)->delete();
            DB::table('mail_pop_uidls')->where('mail_account_id', $account->id)->delete();
            Cache::forget('mail-pop:'.$account->id);
            $account->forceFill(['inbox_messages' => null, 'next_sync_at' => now(), 'status' => 'NEW', 'last_error' => null])->save();
        }
    }

    public function beforeDelete(Model $row): void
    {
        /** @var MailHost $row */
        if ($row->accounts()->exists()) {
            throw ValidationException::withMessages(['id' => __('mail.v.host_in_use')]);
        }
    }
}
