<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A posting list: maintenance bills handed to Accounts together, POST-2612-0001 (user, 2026-12-03). Transport (AnnotechERP 39). */
class TmsBillPosting extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_bill_postings';

    protected $fillable = ['company_id', 'posting_no', 'posted_on', 'note', 'created_by'];

    protected function casts(): array
    {
        return ['posted_on' => 'immutable_date'];
    }
}
