<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A post-budget: one lot of a contract (one row of the Statement of Budget
 * Sheet) — its jobs and, per job, a USD line per head. Numbered on save
 * (PSB-<buyer>-<MMYY>-<seq>); saved it is OPEN and Commercial / Store may
 * issue against it at once (user, 2026-12-06: no approval). Post-Budget
 * (AnnotechERP 41).
 */
class PsbBudget extends BaseModel
{
    use BelongsToTenant;
    use SoftDeletes;

    public const OPEN = 'OPEN';

    public const REVISED = 'REVISED';

    public const CLOSED = 'CLOSED';

    /** An old Statement row brought in from Excel (totals only, never issued against). */
    public const LEGACY = 'LEGACY';

    protected $table = 'psb_budgets';

    protected $fillable = ['company_id', 'budget_no', 'budget_seq', 'revision_no', 'parent_id', 'pre_budget_id', 'pre_budget_no', 'pre_snapshot', 'job_writes', 'status', 'contract_no', 'buyer_id', 'buyer_name', 'budget_date', 'remarks', 'values', 'version', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['budget_seq' => 'integer', 'revision_no' => 'integer', 'budget_date' => 'date', 'values' => 'array', 'pre_snapshot' => 'array', 'job_writes' => 'array', 'version' => 'integer'];
    }

    /** The number as shown: PSB-CNA-1226-0001, a revision with -R1. */
    public function label(): string
    {
        return $this->budget_no.($this->revision_no ? "-R{$this->revision_no}" : '');
    }

    public function editable(): bool
    {
        return $this->status === self::OPEN;
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(PsbBudgetJob::class, 'budget_id')->orderBy('sort_order')->orderBy('job_no');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PsbBudgetLine::class, 'budget_id');
    }
}
