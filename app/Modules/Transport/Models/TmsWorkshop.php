<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A workshop vehicles are repaired at — picked on a maintenance bill, never typed. Transport (AnnotechERP 39). */
class TmsWorkshop extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_workshops';

    protected $fillable = ['company_id', 'code', 'name', 'contact_person', 'phone', 'address', 'remarks', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
