<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One job of a post-budget: its Order Summary order (or typed by hand when
 * the contract is not there), style, quantity and FOB value as budgeted.
 * Post-Budget (AnnotechERP 41).
 */
class PsbBudgetJob extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'psb_budget_jobs';

    protected $fillable = ['company_id', 'budget_id', 'os_order_id', 'job_no', 'style', 'styles', 'pre_keys', 'style_rows', 'qty', 'fob_value', 'sort_order'];

    protected function casts(): array
    {
        return ['styles' => 'array', 'pre_keys' => 'array', 'style_rows' => 'array', 'qty' => 'float', 'fob_value' => 'float', 'sort_order' => 'integer'];
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(PsbBudget::class, 'budget_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PsbBudgetLine::class, 'budget_job_id')->orderBy('sort_order');
    }
}
