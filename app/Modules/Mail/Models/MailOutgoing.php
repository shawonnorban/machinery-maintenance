<?php

declare(strict_types=1);

namespace App\Modules\Mail\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One mail being written or sent (Mail, AnnotechERP 40, step 4): DRAFT while
 * written (autosaved), QUEUED once Send is pressed, SENDING, SENT, or FAILED
 * after its tries — then back with the reason, to fix and send again.
 */
class MailOutgoing extends BaseModel
{
    use BelongsToTenant;

    public const MODES = ['NEW', 'REPLY', 'REPLY_ALL', 'FORWARD'];

    /** Tries before a mail is FAILED, and the wait before each next try (minutes). */
    public const RETRY = [1, 5, 15];

    protected $table = 'mail_outgoing';

    protected $fillable = [
        'company_id', 'user_id', 'mail_account_id', 'status', 'mode', 'source_message_id', 'to', 'cc', 'bcc', 'subject', 'html', 'upload_ids',
        'forward_attachment_ids', 'in_reply_to', 'references', 'message_id', 'attempts', 'next_attempt_at', 'last_error', 'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'to' => 'array', 'cc' => 'array', 'bcc' => 'array', 'upload_ids' => 'array', 'forward_attachment_ids' => 'array',
            'attempts' => 'integer', 'next_attempt_at' => 'datetime', 'sent_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<MailAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(MailAccount::class, 'mail_account_id');
    }

    /** @return BelongsTo<MailMessage, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(MailMessage::class, 'source_message_id');
    }
}
