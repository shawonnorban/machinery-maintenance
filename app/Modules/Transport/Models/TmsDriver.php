<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A driver: a company driver is an HR employee, a rental driver the vendor's. Transport (AnnotechERP 39). */
class TmsDriver extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_drivers';

    protected $fillable = ['company_id', 'driver_type', 'employee_id', 'vendor_id', 'driver_code', 'name', 'phone', 'nid', 'licence_no', 'licence_class', 'licence_expiry', 'photo_id', 'licence_photo_id', 'holiday_pay', 'holiday_mode', 'holiday_rate', 'ot_mode', 'ot_rate', 'remarks', 'active'];

    protected function casts(): array
    {
        return ['licence_expiry' => 'date', 'holiday_pay' => 'boolean', 'active' => 'boolean'];
    }
}
