<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A vehicle paper (fitness, tax token, insurance …); a renewal is a new row and the old one stays as history. Transport (AnnotechERP 39). */
class TmsVehiclePaper extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_vehicle_papers';

    protected $fillable = ['company_id', 'vehicle_id', 'paper_type', 'reference_no', 'issue_date', 'expiry_date', 'cost', 'is_current', 'remarks', 'created_by'];

    protected function casts(): array
    {
        return ['issue_date' => 'date', 'expiry_date' => 'date', 'cost' => 'decimal:2', 'is_current' => 'boolean'];
    }
}
