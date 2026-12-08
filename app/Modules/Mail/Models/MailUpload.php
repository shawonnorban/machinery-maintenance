<?php

declare(strict_types=1);

namespace App\Modules\Mail\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A file someone attached while writing a mail (Mail, AnnotechERP 40, step 4); only its owner may use it. */
class MailUpload extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'mail_uploads';

    protected $fillable = ['company_id', 'user_id', 'filename', 'mime', 'size', 'path'];

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }
}
