<?php

declare(strict_types=1);

namespace App\Modules\Mail\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One part a mail carries (Mail, AnnotechERP 40, step 2), fetched alone by its
 * IMAP section. On our disk only up to the mailbox's auto-download size and
 * for 90 days (user, 2026-12-05); otherwise it opens from the mail server.
 */
class MailAttachment extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'mail_attachments';

    protected $fillable = [
        'company_id', 'mail_message_id', 'section', 'filename', 'mime', 'encoding', 'size', 'content_id', 'is_inline', 'state', 'stored_path', 'stored_size',
        'stored_at', 'last_error',
    ];

    protected function casts(): array
    {
        return ['size' => 'integer', 'is_inline' => 'boolean', 'stored_size' => 'integer', 'stored_at' => 'datetime'];
    }

    /** @return BelongsTo<MailMessage, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(MailMessage::class, 'mail_message_id');
    }
}
