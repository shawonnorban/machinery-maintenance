<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** An employee's transport request: from where to where, when, who travels and why. Transport (AnnotechERP 39). */
class TmsRequest extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_requests';

    protected $fillable = ['company_id', 'request_no', 'requested_by', 'employee_id', 'contact_phone', 'from_destination_id', 'from_place', 'to_destination_id', 'to_place', 'trip_kind',
        'depart_at', 'return_at', 'passengers', 'purpose', 'remarks', 'status', 'trip_id', 'decided_by', 'decided_at', 'reason'];

    protected function casts(): array
    {
        return ['depart_at' => 'immutable_datetime', 'return_at' => 'immutable_datetime', 'decided_at' => 'immutable_datetime'];
    }
}
