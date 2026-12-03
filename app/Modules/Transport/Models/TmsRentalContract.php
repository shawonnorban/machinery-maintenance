<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A rental contract and how its vehicle is billed: by km, day, month or trip. Transport (AnnotechERP 39). */
class TmsRentalContract extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_rental_contracts';

    protected $fillable = ['company_id', 'contract_no', 'vendor_id', 'vehicle_id', 'billing_type', 'rate', 'monthly_amount', 'km_limit', 'extra_km_rate', 'start_date', 'end_date', 'remarks', 'active'];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date', 'rate' => 'decimal:2', 'monthly_amount' => 'decimal:2', 'extra_km_rate' => 'decimal:2', 'active' => 'boolean'];
    }
}
