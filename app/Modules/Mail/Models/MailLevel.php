<?php

declare(strict_types=1);

namespace App\Modules\Mail\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/**
 * One person's own filter over their Inbox (Mail, AnnotechERP 40; Norban's
 * Levels; the user 2026-12-21): a name, a colour and rules (MailLevels),
 * shown under Inbox. Its mails stay in the Inbox too; more can be added by
 * hand (mail_level_messages). Nothing moves on the mail server. Someone
 * else's levels are never seen.
 */
class MailLevel extends BaseModel
{
    use BelongsToTenant;

    public const COLORS = ['indigo', 'green', 'amber', 'sky', 'rose', 'violet', 'slate'];

    protected $table = 'mail_levels';

    protected $fillable = ['company_id', 'user_id', 'name', 'color', 'sort', 'rules'];

    protected function casts(): array
    {
        return ['sort' => 'integer', 'rules' => 'array'];
    }
}
