<?php

declare(strict_types=1);

namespace App\Modules\OrderSummary\Models;

use App\Modules\OrderSummary\Support\BumpsOsCache;
use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/**
 * A department head of the merchandising teams. Order Summary (AnnotechERP 32).
 */
class OsDepartmentHead extends BaseModel
{
    use BelongsToTenant;
    use BumpsOsCache; // a change here makes the kept totals and dashboard stale (OsCache)

    protected $table = 'os_department_heads';

    protected $fillable = ['company_id', 'department_id', 'user_id'];

    protected function casts(): array
    {
        return [];
    }
}
