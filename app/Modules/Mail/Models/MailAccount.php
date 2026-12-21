<?php

declare(strict_types=1);

namespace App\Modules\Mail\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\PermissionResolver;
use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One person's mail account — their address on the company's mail server (Mail,
 * AnnotechERP 40) — with its last login test. Set by the admin; only its own
 * person (user_id) ever sees its mail.
 */
class MailAccount extends BaseModel
{
    use BelongsToTenant;

    public const STATUSES = ['NEW', 'OK', 'LOGIN', 'CERTIFICATE', 'UNREACHABLE'];

    protected $table = 'mail_accounts';

    protected $fillable = [
        'company_id', 'user_id', 'mail_host_id', 'email', 'display_name', 'login', 'password', 'status', 'last_error', 'tested_at',
        'inbox_messages', 'sync_enabled', 'history_months', 'auto_download_mb', 'active', 'remarks', 'created_by',
        'sync_state', 'next_sync_at', 'last_sync_at', 'last_sync_ok_at', 'last_sync_ms', 'last_sync_new', 'sync_error', 'fail_count', 'opened_at',
    ];

    protected $hidden = ['password'];

    /** The account is what opens Mail to its person: what was worked out about permissions before this save no longer holds. */
    protected static function booted(): void
    {
        static::saved(static fn () => app(PermissionResolver::class)->flush());
    }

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

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<MailboxFolder, $this> */
    public function folders(): HasMany
    {
        return $this->hasMany(MailboxFolder::class, 'mail_account_id');
    }
}
