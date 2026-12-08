<?php

declare(strict_types=1);

namespace App\Modules\Mail\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** One of a person's signatures (Mail, AnnotechERP 40, step 4): at most one is put under new mail, one under replies. */
class MailSignature extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'mail_signatures';

    protected $fillable = ['company_id', 'user_id', 'name', 'html', 'for_new', 'for_reply'];

    protected function casts(): array
    {
        return ['for_new' => 'boolean', 'for_reply' => 'boolean'];
    }
}
