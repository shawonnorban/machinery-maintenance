<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/**
 * A column group of the Post-Budget Statement sheet (01. Invoice & Order …). Post-Budget Statement Column Setup (AnnotechERP 41, 2026-12-07).
 */
class PsbGroup extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'psb_groups';

    protected $fillable = ['company_id', 'code', 'name', 'sort_order', 'tone', 'is_system', 'active'];

    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'is_system' => 'boolean', 'active' => 'boolean'];
    }
}
