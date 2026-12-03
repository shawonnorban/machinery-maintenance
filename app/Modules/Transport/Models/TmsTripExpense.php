<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A cost on the road: toll, parking, ferry, fuel or other. Transport (AnnotechERP 39). */
class TmsTripExpense extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_trip_expenses';

    protected $fillable = ['company_id', 'trip_id', 'advance_id', 'kind', 'amount', 'note', 'receipt_photo_id', 'client_ref', 'created_by'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }
}
