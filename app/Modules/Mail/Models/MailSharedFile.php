<?php

declare(strict_types=1);

namespace App\Modules\Mail\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A file sent as a link because it was too big for the mail server (Mail, AnnotechERP 40, step 4); 30 days, downloads counted. */
class MailSharedFile extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'mail_shared_files';

    protected $fillable = ['company_id', 'mail_outgoing_id', 'filename', 'mime', 'size', 'path', 'expires_at', 'downloads', 'last_downloaded_at'];

    protected function casts(): array
    {
        return ['size' => 'integer', 'expires_at' => 'datetime', 'downloads' => 'integer', 'last_downloaded_at' => 'datetime'];
    }
}
