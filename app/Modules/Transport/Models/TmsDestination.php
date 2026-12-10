<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A place trips go to, with its one-way distance. Transport (AnnotechERP 39). */
class TmsDestination extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_destinations';

    protected $fillable = ['company_id', 'code', 'name', 'address', 'distance_km', 'remarks', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'distance_km' => 'decimal:1'];
    }
}
