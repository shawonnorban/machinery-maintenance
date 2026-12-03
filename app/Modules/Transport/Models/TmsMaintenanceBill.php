<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A workshop bill for a vehicle. Transport (AnnotechERP 39). */
class TmsMaintenanceBill extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_maintenance_bills';

    protected $fillable = ['company_id', 'vehicle_id', 'job_no', 'kind', 'status', 'opened_at', 'closed_at', 'odometer_km', 'problem', 'service_plan_id', 'opened_by', 'closed_by', 'bill_no', 'bill_date', 'month_of', 'workshop_name', 'workshop_id', 'paid_by', 'total_amount', 'source', 'remarks', 'photo_id', 'client_ref'];

    protected function casts(): array
    {
        return ['bill_date' => 'date', 'total_amount' => 'decimal:2', 'opened_at' => 'immutable_datetime', 'closed_at' => 'immutable_datetime'];
    }
}
