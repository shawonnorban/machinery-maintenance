<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A driver's pay for a month: night bill, holiday pay and OT from his trips and days. Transport (AnnotechERP 39). */
class TmsDriverPay extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_driver_pays';

    protected $fillable = ['company_id', 'driver_id', 'month', 'trips', 'duties', 'night_bill', 'holiday_bill', 'ot_minutes', 'ot_amount', 'total', 'status', 'approved_by', 'approved_at', 'paid_on', 'payment_method', 'payment_ref', 'remarks', 'pay_period_id', 'payroll_sent_at'];

    protected function casts(): array
    {
        return ['night_bill' => 'decimal:2', 'holiday_bill' => 'decimal:2', 'ot_amount' => 'decimal:2', 'total' => 'decimal:2', 'approved_at' => 'immutable_datetime', 'paid_on' => 'date', 'payroll_sent_at' => 'immutable_datetime'];
    }
}
