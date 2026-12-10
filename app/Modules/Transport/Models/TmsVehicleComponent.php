<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A tyre or battery on a vehicle, from fitting to removal. Transport (AnnotechERP 39). */
class TmsVehicleComponent extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_vehicle_components';

    protected $fillable = ['company_id', 'vehicle_id', 'kind', 'serial_no', 'brand', 'position', 'fitted_on', 'fitted_km', 'replace_after_km', 'replace_by', 'removed_on', 'removed_km', 'cost', 'remarks'];

    protected function casts(): array
    {
        return ['fitted_on' => 'date', 'replace_by' => 'date', 'removed_on' => 'date', 'cost' => 'decimal:2'];
    }
}
