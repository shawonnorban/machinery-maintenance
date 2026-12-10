<?php

declare(strict_types=1);

namespace App\Modules\Mail\Resources;

use App\Modules\Erp\Support\ResourceDefinition;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailHost;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Mail → Setup → Mailboxes (AnnotechERP 40, step 1): one address on the
 * company's server. The server login is the part before "@" unless set
 * (Norban's Outlook logs in as "shawon.mis"); a password is kept only for a
 * server without the master user. Nothing is deleted — a mailbox is switched
 * off, which also stops its sync.
 */
class MailAccountResource extends ResourceDefinition
{
    public function key(): string
    {
        return 'mail-mailboxes';
    }

    public function model(): string
    {
        return MailAccount::class;
    }

    public function viewPermission(): string
    {
        return 'mail.accounts.manage';
    }

    public function deletable(): bool
    {
        return false;
    }

    public function columns(): array
    {
        return ['email', 'display_name', 'login', 'mail_host_id', 'status', 'last_error', 'inbox_messages', 'sync_enabled', 'history_months', 'auto_download_mb', 'active', 'remarks'];
    }

    public function booleans(): array
    {
        return ['sync_enabled', 'active'];
    }

    public function defaults(): array
    {
        return ['sync_enabled' => true, 'history_months' => 12, 'auto_download_mb' => 10, 'active' => true, 'status' => 'NEW'];
    }

    public function query(): Builder
    {
        return MailAccount::query()->with(['host:id,name', 'users:id,name,email'])->orderBy('email');
    }

    public function present(Model $row): array
    {
        /** @var MailAccount $row */
        $out = parent::present($row);
        $users = $row->relationLoaded('users') ? $row->users : $row->users()->get(['users.id', 'users.name', 'users.email']);

        return $out + [
            'server' => $row->host?->name,
            'tested_at' => $row->tested_at?->toIso8601String(),
            'users' => $users->map(fn ($u): array => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'can_send' => (bool) $u->pivot->can_send])->values()->all(),
            'user_names' => $users->pluck('name')->implode(', '),
            'user_count' => $users->count(),
        ];
    }

    public function rules(?Model $row): array
    {
        $req = $row ? 'sometimes' : 'required';
        $company = app(TenantContext::class)->companyId();

        return [
            'mail_host_id' => [$req, 'string', Rule::exists('mail_hosts', 'id')->where('company_id', $company)],
            'email' => [$req, 'string', 'email', 'max:255', Rule::unique('mail_accounts', 'email')->where('company_id', $company)->ignore($row?->getKey())],
            'display_name' => ['nullable', 'string', 'max:255'],
            'login' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
            'sync_enabled' => ['sometimes', 'boolean'],
            'history_months' => ['sometimes', 'integer', 'between:1,120'],
            'auto_download_mb' => ['sometimes', 'integer', 'between:0,150'],
            'active' => ['sometimes', 'boolean'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function beforeSave(array $data, ?Model $row): array
    {
        /** @var MailAccount|null $row */
        if (isset($data['email'])) {
            $data['email'] = strtolower(trim((string) $data['email']));
        }
        if (array_key_exists('login', $data) && blank($data['login'])) {
            unset($data['login']);
        }
        if (! $row && empty($data['login'])) {
            $data['login'] = strstr((string) $data['email'], '@', true) ?: (string) $data['email'];
        }
        if (array_key_exists('password', $data) && blank($data['password'])) {
            unset($data['password']); // blank on an edit keeps the stored one
        }

        $host = MailHost::query()->find($data['mail_host_id'] ?? $row?->mail_host_id);
        if ($host?->auth_mode === 'MAILBOX' && ! isset($data['password']) && blank($row?->getRawOriginal('password'))) {
            throw ValidationException::withMessages(['password' => __('mail.v.password_needed')]);
        }
        if ($host?->auth_mode === 'MASTER') {
            $data['password'] = null; // the master user logs in; no mailbox password is kept
        }

        // A changed address, login or server has not been tested.
        if ($row !== null && collect(['email', 'login', 'mail_host_id', 'password'])->contains(fn (string $k): bool => array_key_exists($k, $data) && $data[$k] !== null && (string) $data[$k] !== (string) $row->getAttribute($k))) {
            $data['status'] = 'NEW';
            $data['last_error'] = null;
        }
        if ($row === null) {
            $data['created_by'] = $this->actingUserId();
        }

        return $data;
    }
}
