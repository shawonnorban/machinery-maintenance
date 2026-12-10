<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A replaced odometer: the old meter's last reading and the new one's first, approved before the vehicle reads from it. Transport (AnnotechERP 39). */
class TmsMeterChange extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_meter_changes';

    protected $fillable = ['company_id', 'vehicle_id', 'changed_at', 'old_end_km', 'new_start_km', 'reason', 'photo_id', 'status', 'requested_by', 'decided_by', 'decided_at', 'decision_note'];

    protected function casts(): array
    {
        return ['changed_at' => 'datetime', 'decided_at' => 'datetime'];
    }
}
