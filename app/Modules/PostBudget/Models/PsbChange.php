<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Models;

use App\Shared\Concerns\BelongsToTenant;
use App\Shared\Models\BaseModel;

/**
 * One change to a post-budget (created, a header field, a job, a head's USD,
 * deleted) — the audit log that replaces Excel's `=old*0+new`. Post-Budget
 * (AnnotechERP 41).
 */
class PsbChange extends BaseModel
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $table = 'psb_changes';

    protected $fillable = ['company_id', 'subject', 'subject_id', 'buyer_id', 'kind', 'column_key', 'old_value', 'new_value', 'batch', 'changed_by', 'changed_at'];

    protected function casts(): array
    {
        return ['changed_at' => 'datetime'];
    }
}
