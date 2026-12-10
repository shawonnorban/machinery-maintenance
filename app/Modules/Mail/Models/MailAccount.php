<?php

declare(strict_types=1);

namespace App\Modules\Mail\Models;

use App\Modules\Identity\Models\User;
use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One mailbox — an address on the company's mail server (Mail, AnnotechERP
 * 40, step 1) — with its last login test. Who sees it is mail_account_users.
 */
class MailAccount extends BaseModel
{
    use BelongsToTenant;

    public const STATUSES = ['NEW', 'OK', 'LOGIN', 'CERTIFICATE', 'UNREACHABLE'];

    protected $table = 'mail_accounts';

    protected $fillable = [
        'company_id', 'mail_host_id', 'email', 'display_name', 'login', 'password', 'status', 'last_error', 'tested_at',
        'inbox_messages', 'sync_enabled', 'history_months', 'auto_download_mb', 'active', 'remarks', 'created_by',
        'sync_state', 'next_sync_at', 'last_sync_at', 'last_sync_ok_at', 'last_sync_ms', 'last_sync_new', 'sync_error', 'fail_count', 'opened_at',
    ];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return [
            'password' => 'encrypted', 'tested_at' => 'datetime', 'inbox_messages' => 'integer', 'sync_enabled' => 'boolean',
            'history_months' => 'integer', 'auto_download_mb' => 'integer', 'active' => 'boolean',
            'next_sync_at' => 'datetime', 'last_sync_at' => 'datetime', 'last_sync_ok_at' => 'datetime', 'last_sync_ms' => 'integer',
            'last_sync_new' => 'integer', 'fail_count' => 'integer', 'opened_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<MailHost, $this> */
    public function host(): BelongsTo
    {
        return $this->belongsTo(MailHost::class, 'mail_host_id');
    }

    /** @return HasMany<MailAccountUser, $this> */
    public function grants(): HasMany
    {
        return $this->hasMany(MailAccountUser::class, 'mail_account_id');
    }

    /** @return HasMany<MailboxFolder, $this> */
    public function folders(): HasMany
    {
        return $this->hasMany(MailboxFolder::class, 'mail_account_id');
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'mail_account_users', 'mail_account_id', 'user_id')->withPivot('can_send');
    }
}
