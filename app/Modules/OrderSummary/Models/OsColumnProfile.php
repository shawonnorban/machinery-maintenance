<?php

declare(strict_types=1);

namespace App\Modules\OrderSummary\Models;

use App\Modules\OrderSummary\Support\BumpsOsCache;
use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/**
 * A Column Access profile for one sheet (os | ds): groups and columns hidden,
 * view-only or editable for whoever holds it (ColumnProfiles).
 */
class OsColumnProfile extends BaseModel
{
    use BelongsToTenant;
    use BumpsOsCache; // what a person sees in the kept totals changes with it (OsCache)

    protected $table = 'os_column_profiles';

    protected $fillable = ['company_id', 'sheet', 'name', 'grants', 'updated_by'];

    protected function casts(): array
    {
        return ['grants' => 'array'];
    }
}
