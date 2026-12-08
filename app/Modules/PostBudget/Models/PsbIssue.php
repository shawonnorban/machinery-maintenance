<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An issue against a contract's budget lines: date, who, supplier, PI / WO
 * number, the USD per line. IMPORT ones came from a cost sheet's PI columns.
 * A cancelled one stays (with who and why) and no longer counts. Post-Budget
 * (AnnotechERP 41).
 */
class PsbIssue extends BaseModel
{
    use BelongsToTenant;

    public const MANUAL = 'MANUAL';

    public const IMPORT = 'IMPORT';

    protected $table = 'psb_issues';

    protected $fillable = ['company_id', 'issue_no', 'issue_seq', 'contract_no', 'budget_id', 'issue_date', 'supplier_id', 'supplier_name', 'ref_no', 'source', 'remarks', 'issued_by', 'cancelled_at', 'cancelled_by', 'cancel_reason'];

    protected function casts(): array
    {
        return ['issue_seq' => 'integer', 'issue_date' => 'date', 'cancelled_at' => 'datetime'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PsbIssueLine::class, 'issue_id');
    }
}
