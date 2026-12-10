<?php

declare(strict_types=1);

namespace App\Modules\Transport\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A rental vendor: who hires out vehicles and drivers. Transport (AnnotechERP 39). */
class TmsVendor extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'tms_vendors';

    protected $fillable = ['company_id', 'code', 'name', 'contact_person', 'phone', 'email', 'address', 'trade_license_no', 'remarks', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
