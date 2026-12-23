<?php

declare(strict_types=1);

namespace App\Modules\Mail\Resources;

use App\Modules\Erp\Support\ResourceDefinition;
use App\Modules\Identity\Models\User;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailHost;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Mail → Setup → Mail Accounts (AnnotechERP 40; the user, 2026-12-20): the
 * admin sets each person's own mail account — one a person, one person an
 * account. With it the person sees the Mail module; switched off, or without
 * one, they do not. The server login is the part before "@" unless set
 * (Norban's Outlook logs in as "shawon.mis"); a password is kept only for a
 * server without the master user. Nothing is deleted — an account is
 * switched off, which also stops its sync.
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
        return ['user_id', 'email', 'display_name', 'login', 'mail_host_id', 'status', 'last_error', 'inbox_messages', 'sync_enabled', 'history_months', 'auto_download_mb', 'active', 'remarks'];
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
        return MailAccount::query()->with(['host:id,name', 'user:id,name,email'])->orderBy('email');
    }

    public function present(Model $row): array
    {
        /** @var MailAccount $row */
        $out = parent::present($row);

        return $out + [
            'server' => $row->host?->name,
            'tested_at' => $row->tested_at?->toIso8601String(),
            'user_name' => $row->user?->name,
            'user_email' => $row->user?->email,
        ];
    }

    public function rules(?Model $row): array
    {
        $req = $row ? 'sometimes' : 'required';
        $company = app(TenantContext::class)->companyId();

        return [
            'user_id' => [$req, 'string', Rule::exists('company_users', 'user_id')->where('company_id', $company)->where('status', 'ACTIVE'),
                Rule::unique('mail_accounts', 'user_id')->where('company_id', $company)->ignore($row?->getKey())],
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

    public function messages(): array
    {
        return ['user_id.required' => __('mail.v.person_needed'), 'user_id.unique' => __('mail.v.person_has_one')];
    }

    public function beforeSave(array $data, ?Model $row): array
    {
        /** @var MailAccount|null $row */
        // The name on sent mail is the person's, unless the admin wrote another.
        if ($row === null && blank($data['display_name'] ?? null)) {
            $data['display_name'] = User::query()->whereKey($data['user_id'])->value('name');
        }
        // Handed to another person: how the last one had sorted it is not theirs to see.
        if ($row !== null && array_key_exists('user_id', $data) && $data['user_id'] !== $row->user_id) {
            DB::table('mail_level_messages')->where('mail_account_id', $row->id)->delete();
        }
        if (isset($data['email'])) {
            $data['email'] = strtolower(trim((string) $data['email']));
        }
        if (array_key_exists('login', $data) && blank($data['login'])) {
            unset($data['login']);
        }
        // Outlook's "User Name" (user, 2026-12-23): the part before @, as staff type it there — shawon.mis, not the whole address.
        $userName = static fn (string $email): string => strstr($email, '@', true) ?: $email;
        if (! $row && empty($data['login'])) {
            $data['login'] = $userName((string) $data['email']);
        }
        if ($row !== null && ! isset($data['login']) && isset($data['email']) && $data['email'] !== $row->email
            && in_array((string) $row->login, [$userName((string) $row->email), (string) $row->email], true)) {
            $data['login'] = $userName($data['email']); // a new address brings its own user name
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
