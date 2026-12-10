<?php

declare(strict_types=1);

namespace App\Modules\Mail\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something a person did on the mail screen, on its way to the server
 * (Mail, AnnotechERP 40, step 3): SEEN / UNSEEN / FLAG / UNFLAG / MOVE / DELETE.
 */
class MailPendingAction extends BaseModel
{
    use BelongsToTenant;

    public const ACTIONS = ['SEEN', 'UNSEEN', 'FLAG', 'UNFLAG', 'ANSWER', 'MOVE', 'DELETE'];

    /** After this many failed tries an action is given up (a move or delete is undone here). */
    public const MAX_ATTEMPTS = 5;

    protected $table = 'mail_pending_actions';

    protected $fillable = ['company_id', 'mail_account_id', 'mail_folder_id', 'mail_message_id', 'uid', 'action', 'target_path', 'attempts', 'last_error', 'user_id'];

    protected function casts(): array
    {
        return ['uid' => 'integer', 'attempts' => 'integer'];
    }

    /** @return BelongsTo<MailboxFolder, $this> */
    public function folder(): BelongsTo
    {
        return $this->belongsTo(MailboxFolder::class, 'mail_folder_id');
    }
}
