<?php

declare(strict_types=1);

namespace App\Modules\Mail\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/**
 * A mail joined to an ERP record, or to the AI Import row it was sent to
 * (Mail, AnnotechERP 40, step 6). Kept by the mail's Message-ID within its
 * mailbox, so a move between folders keeps it.
 */
class MailLink extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'mail_links';

    protected $fillable = ['company_id', 'mail_account_id', 'message_key', 'type', 'ref', 'created_by'];

    /** What links a mail: its Message-ID, or its place for a mail without one. */
    public static function keyOf(MailMessage $m): string
    {
        return $m->message_id ?: "uid:{$m->mail_folder_id}:{$m->uid}";
    }
}
