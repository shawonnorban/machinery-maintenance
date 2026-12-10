<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One budget line's USD in an issue. Post-Budget (AnnotechERP 41). */
class PsbIssueLine extends BaseModel
{
    use BelongsToTenant;

    protected $table = 'psb_issue_lines';

    protected $fillable = ['company_id', 'issue_id', 'budget_line_id', 'usd'];

    protected function casts(): array
    {
        return ['usd' => 'float'];
    }

    public function issue(): BelongsTo
    {
        return $this->belongsTo(PsbIssue::class, 'issue_id');
    }
}
