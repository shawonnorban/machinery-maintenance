<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A rental vehicle's day: started and ended with the odometer and a photo; the driver's OT and holiday pay for it. Transport (AnnotechERP 39). */
class TmsDuty extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_duties';

    protected $fillable = ['company_id', 'vehicle_id', 'driver_id', 'duty_date', 'status', 'start_km', 'start_photo_id', 'started_at', 'end_km', 'end_photo_id', 'ended_at',
        'started_by', 'ended_by', 'setting_id', 'holiday', 'duty_minutes', 'ot_minutes', 'ot_amount', 'holiday_bill', 'pay_total', 'remarks'];

    protected function casts(): array
    {
        return ['duty_date' => 'date', 'started_at' => 'immutable_datetime', 'ended_at' => 'immutable_datetime', 'holiday' => 'boolean',
            'ot_amount' => 'decimal:2', 'holiday_bill' => 'decimal:2', 'pay_total' => 'decimal:2'];
    }
}
