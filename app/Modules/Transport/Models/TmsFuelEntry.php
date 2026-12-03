<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A fuel fill: litres, price, odometer, and the km a litre gave since the last fill. Transport (AnnotechERP 39). */
class TmsFuelEntry extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_fuel_entries';

    protected $fillable = ['company_id', 'vehicle_id', 'driver_id', 'advance_id', 'filled_at', 'odometer_km', 'litres', 'unit_price', 'amount', 'fuel_type', 'station', 'receipt_photo_id', 'km_since', 'km_per_litre', 'low', 'remarks', 'client_ref', 'created_by'];

    protected function casts(): array
    {
        return ['filled_at' => 'immutable_datetime', 'litres' => 'decimal:2', 'unit_price' => 'decimal:2', 'amount' => 'decimal:2', 'km_per_litre' => 'decimal:2', 'low' => 'boolean'];
    }
}
