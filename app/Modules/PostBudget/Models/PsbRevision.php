<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/** A post-budget as it was before a revise (step 6): its jobs and heads, frozen. */
class PsbRevision extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'psb_revisions';

    protected $fillable = ['company_id', 'budget_id', 'revision_no', 'label', 'pre_budget_no', 'snapshot', 'revised_by', 'revised_at'];

    protected function casts(): array
    {
        return ['revision_no' => 'integer', 'snapshot' => 'array', 'revised_at' => 'datetime'];
    }
}
