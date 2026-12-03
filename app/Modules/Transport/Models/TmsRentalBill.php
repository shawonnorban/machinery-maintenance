<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A rental vendor's monthly bill for one contract. Transport (AnnotechERP 39). */
class TmsRentalBill extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_rental_bills';

    protected $fillable = ['company_id', 'bill_no', 'contract_id', 'vendor_id', 'vehicle_id', 'month', 'billing_type', 'days', 'km', 'trips', 'base_amount', 'extra_km', 'extra_amount', 'fines', 'total', 'vendor_bill_no', 'vendor_amount', 'status', 'approved_by', 'approved_at', 'paid_on', 'remarks'];

    protected function casts(): array
    {
        return ['base_amount' => 'decimal:2', 'extra_amount' => 'decimal:2', 'fines' => 'decimal:2', 'total' => 'decimal:2', 'vendor_amount' => 'decimal:2', 'approved_at' => 'immutable_datetime', 'paid_on' => 'date'];
    }
}
