<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A company's remembered match of an Excel heading to an import field. Post-Budget (AnnotechERP 41). */
class PsbImportMap extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'psb_import_maps';

    protected $fillable = ['company_id', 'heading', 'field'];
}
