<?php

declare(strict_types=1);

namespace App\Modules\Mail\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** One entry of a person's own address book (Mail, AnnotechERP 40, step 4). */
class MailContact extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'mail_contacts';

    protected $fillable = ['company_id', 'user_id', 'name', 'email', 'organisation', 'phone', 'notes'];
}
