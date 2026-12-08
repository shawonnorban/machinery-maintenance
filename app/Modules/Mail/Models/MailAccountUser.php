<?php

declare(strict_types=1);

namespace App\Modules\Mail\Models;

use App\Modules\Identity\Models\User;
use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One person given one mailbox, and whether they may send from it (Mail, AnnotechERP 40, step 1). */
class MailAccountUser extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'mail_account_users';

    protected $fillable = ['company_id', 'mail_account_id', 'user_id', 'can_send', 'assigned_by'];

    protected function casts(): array
    {
        return ['can_send' => 'boolean'];
    }

    /** @return BelongsTo<MailAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(MailAccount::class, 'mail_account_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
