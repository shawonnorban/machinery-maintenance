<?php

declare(strict_types=1);

namespace App\Modules\Mail\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One mail as sync brought it in (Mail, AnnotechERP 40, step 2): its list data,
 * flags, the plain text and the gzip file of its HTML. The server stays the
 * source; this is its copy.
 */
class MailMessage extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'mail_messages';

    protected $fillable = [
        'company_id', 'mail_account_id', 'mail_folder_id', 'uid', 'message_id', 'in_reply_to', 'references', 'thread_key', 'subject', 'from_name', 'from_email',
        'to', 'cc', 'bcc', 'reply_to', 'sent_at', 'received_at', 'size', 'is_read', 'is_flagged', 'is_answered', 'is_draft', 'has_attachments', 'preview',
        'text_body', 'html_file', 'body_truncated', 'hidden_at', 'body_parts',
    ];

    protected $hidden = ['text_body', 'search'];

    protected function casts(): array
    {
        return [
            'uid' => 'integer', 'body_parts' => 'array', 'to' => 'array', 'cc' => 'array', 'bcc' => 'array', 'reply_to' => 'array', 'sent_at' => 'datetime', 'received_at' => 'datetime',
            'size' => 'integer', 'is_read' => 'boolean', 'is_flagged' => 'boolean', 'is_answered' => 'boolean', 'is_draft' => 'boolean',
            'has_attachments' => 'boolean', 'body_truncated' => 'boolean', 'hidden_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<MailboxFolder, $this> */
    public function folder(): BelongsTo
    {
        return $this->belongsTo(MailboxFolder::class, 'mail_folder_id');
    }

    /** @return BelongsTo<MailAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(MailAccount::class, 'mail_account_id');
    }

    /** @return HasMany<MailAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(MailAttachment::class, 'mail_message_id');
    }
}
