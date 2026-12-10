<?php

declare(strict_types=1);

namespace App\Modules\OrderSummary\Models;

use App\Modules\OrderSummary\Support\BumpsOsCache;
use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** Who holds which Column Access profile on a sheet (one per person per sheet). */
class OsColumnProfileUser extends BaseModel
{
    use BelongsToTenant;
    use BumpsOsCache;

    protected $table = 'os_column_profile_users';

    protected $fillable = ['company_id', 'sheet', 'user_id', 'profile_id'];

    protected function casts(): array
    {
        return [];
    }
}
