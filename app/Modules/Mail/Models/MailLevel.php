<?php

declare(strict_types=1);

namespace App\Modules\Mail\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One person's own group of the mailboxes given to them (Mail, AnnotechERP
 * 40, step 3; Norban's Levels): shown under Inbox, its unread the sum of its
 * mailboxes' Inboxes. Someone else's levels are never seen.
 */
class MailLevel extends BaseModel
{
    use BelongsToTenant;

    public const COLORS = ['indigo', 'green', 'amber', 'sky', 'rose', 'violet', 'slate'];

    protected $table = 'mail_levels';

    protected $fillable = ['company_id', 'user_id', 'name', 'color', 'sort'];

    protected function casts(): array
    {
        return ['sort' => 'integer'];
    }

    /** @return BelongsToMany<MailAccount, $this> */
    public function accounts(): BelongsToMany
    {
        return $this->belongsToMany(MailAccount::class, 'mail_level_accounts', 'mail_level_id', 'mail_account_id')
            ->withPivot(['id', 'company_id'])->withTimestamps();
    }
}
