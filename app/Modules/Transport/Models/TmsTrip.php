<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A trip: a vehicle and a driver for one or more requests, started and ended with the odometer. Transport (AnnotechERP 39). */
class TmsTrip extends BaseModel
{
    use BelongsToTenant;

    public const OPEN = ['SCHEDULED', 'STARTED'];

    protected $table = 'tms_trips';

    protected $fillable = ['company_id', 'trip_no', 'vehicle_id', 'driver_id', 'duty_id', 'kind', 'destination', 'planned_start_at', 'planned_end_at', 'passengers', 'status', 'accepted_at', 'accepted_by',
        'start_km', 'start_photo_id', 'end_km', 'end_photo_id', 'started_at', 'ended_at', 'started_by', 'ended_by', 'warnings', 'driver_type', 'setting_id', 'holiday', 'duty_minutes',
        'night_bill', 'holiday_bill', 'ot_minutes', 'ot_amount', 'pay_total', 'cancel_reason', 'remarks', 'created_by'];

    protected function casts(): array
    {
        return ['planned_start_at' => 'immutable_datetime', 'planned_end_at' => 'immutable_datetime', 'accepted_at' => 'immutable_datetime', 'started_at' => 'immutable_datetime', 'ended_at' => 'immutable_datetime',
            'warnings' => 'array', 'holiday' => 'boolean', 'night_bill' => 'decimal:2', 'holiday_bill' => 'decimal:2', 'ot_amount' => 'decimal:2', 'pay_total' => 'decimal:2'];
    }
}
