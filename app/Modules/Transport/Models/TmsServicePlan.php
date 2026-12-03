<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A service every so many km or days (engine oil, brakes …), and when it was last done. Transport (AnnotechERP 39). */
class TmsServicePlan extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_service_plans';

    protected $fillable = ['company_id', 'vehicle_id', 'name', 'every_km', 'every_days', 'last_km', 'last_on', 'remarks', 'active'];

    protected function casts(): array
    {
        return ['last_on' => 'date', 'active' => 'boolean'];
    }
}
