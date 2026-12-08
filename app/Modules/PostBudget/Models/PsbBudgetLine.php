<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One budget line of a job: a head's USD (Yarn, Woven Fabric, AOP,
 * Embellishment, Knitting, Dyeing, CM — one each), or one accessory item
 * with its unit / qty / rate kept in `info`. Issues are made against a line.
 * Post-Budget (AnnotechERP 41).
 */
class PsbBudgetLine extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'psb_budget_lines';

    protected $fillable = ['company_id', 'budget_id', 'budget_job_id', 'head', 'accessory_item_id', 'item_name', 'supplier_id', 'usd', 'info', 'sort_order'];

    protected function casts(): array
    {
        return ['usd' => 'float', 'info' => 'array', 'sort_order' => 'integer'];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(PsbBudgetJob::class, 'budget_job_id');
    }
}
