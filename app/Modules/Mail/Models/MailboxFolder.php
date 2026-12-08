<?php

declare(strict_types=1);

namespace App\Modules\Mail\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One server folder of a mailbox and where sync stands in it (Mail, AnnotechERP 40, step 2). */
class MailboxFolder extends BaseModel
{
    use BelongsToTenant;

    /** The order folders sync in and show in: the Inbox first. */
    public const SORT = ['inbox' => 10, 'sent' => 20, 'drafts' => 30, 'junk' => 40, 'trash' => 50, 'archive' => 60, 'other' => 70];

    protected $table = 'mail_folders';

    protected $fillable = [
        'company_id', 'mail_account_id', 'path', 'name', 'delimiter', 'kind', 'selectable', 'uid_validity', 'uid_next', 'last_uid', 'backfill_uid',
        'backfill_done', 'server_messages', 'server_unseen', 'local_messages', 'local_unread', 'window_messages', 'flags_checked_at', 'reconciled_at',
        'synced_at', 'last_error', 'sort',
    ];

    protected function casts(): array
    {
        return [
            'selectable' => 'boolean', 'backfill_done' => 'boolean', 'uid_validity' => 'integer', 'uid_next' => 'integer', 'last_uid' => 'integer',
            'backfill_uid' => 'integer', 'server_messages' => 'integer', 'server_unseen' => 'integer', 'local_messages' => 'integer', 'local_unread' => 'integer',
            'window_messages' => 'integer', 'flags_checked_at' => 'datetime', 'reconciled_at' => 'datetime', 'synced_at' => 'datetime', 'sort' => 'integer',
        ];
    }

    /** @return BelongsTo<MailAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(MailAccount::class, 'mail_account_id');
    }

    /** @return HasMany<MailMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(MailMessage::class, 'mail_folder_id');
    }
}
