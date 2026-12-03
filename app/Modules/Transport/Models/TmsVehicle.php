<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A vehicle of the fleet, own or rented. Transport (AnnotechERP 39). */
class TmsVehicle extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_vehicles';

    protected $fillable = ['company_id', 'reg_no', 'name', 'category', 'ownership', 'vendor_id', 'driver_id', 'factory_id', 'unit_label', 'seats', 'model_year', 'purchase_date', 'registration_date', 'engine_cc', 'fuel_type', 'purchase_value', 'useful_life_years', 'salvage_value', 'licence_class', 'fine_payer', 'assigned_employee_id', 'odometer_km', 'km_per_litre_norm', 'status', 'remarks', 'disposed_on', 'disposal_kind', 'disposal_value', 'disposal_note'];

    protected function casts(): array
    {
        return ['purchase_date' => 'date', 'registration_date' => 'date', 'purchase_value' => 'decimal:2'];
    }
}
