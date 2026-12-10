<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** Driver pay and duty settings for one driver type from a date on; a change is a new row, so old trips keep their rates. Transport (AnnotechERP 39). */
class TmsSetting extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_settings';

    protected $fillable = ['company_id', 'factory_id', 'driver_type', 'effective_from', 'duty_start', 'duty_end', 'night_bill_after', 'night_mode', 'night_bill_amount', 'night_rate', 'holiday_mode', 'holiday_duty_amount', 'holiday_rate', 'ot_mode', 'ot_amount', 'ot_rate', 'duty_limit_hours', 'remarks', 'created_by'];

    protected function casts(): array
    {
        return ['effective_from' => 'date', 'night_bill_amount' => 'decimal:2', 'holiday_duty_amount' => 'decimal:2', 'ot_rate' => 'decimal:2', 'night_rate' => 'decimal:2', 'holiday_rate' => 'decimal:2', 'ot_amount' => 'decimal:2', 'duty_limit_hours' => 'decimal:1'];
    }
}
