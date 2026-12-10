<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A driver's cash advance: given, spent (fuel fills, trip expenses and lines ticked onto it), settled. Transport (AnnotechERP 39). */
class TmsAdvance extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_advances';

    protected $fillable = ['company_id', 'advance_no', 'driver_id', 'vehicle_id', 'given_on', 'amount', 'purpose', 'payment_method', 'payment_ref', 'status', 'spent', 'balance', 'settled_on', 'settled_by', 'settle_note', 'remarks', 'given_by'];

    protected function casts(): array
    {
        return ['given_on' => 'date', 'settled_on' => 'date', 'amount' => 'decimal:2', 'spent' => 'decimal:2', 'balance' => 'decimal:2'];
    }
}
