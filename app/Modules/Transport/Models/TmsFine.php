<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A traffic case and its fine, charged to the party fixed on the vehicle. Transport (AnnotechERP 39). */
class TmsFine extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_fines';

    protected $fillable = ['company_id', 'case_no', 'vehicle_id', 'driver_id', 'case_date', 'reason', 'amount', 'payer', 'documents_held', 'status', 'paid_on', 'rental_bill_id', 'remarks', 'pay_period_id', 'payroll_sent_at'];

    protected function casts(): array
    {
        return ['case_date' => 'date', 'paid_on' => 'date', 'amount' => 'decimal:2'];
    }
}
