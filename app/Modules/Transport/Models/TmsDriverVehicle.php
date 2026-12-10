<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A vehicle a driver usually drives. Transport (AnnotechERP 39). */
class TmsDriverVehicle extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_driver_vehicles';

    protected $fillable = ['company_id', 'driver_id', 'vehicle_id'];

    protected function casts(): array
    {
        return [];
    }
}
