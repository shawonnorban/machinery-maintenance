<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Http\Controllers\Api\Concerns;

use App\Modules\OrderSummary\Support\OrderScope;
use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PostBudget\Models\PsbChange;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * The post-budgets a user reaches (their Merchandising Team's buyers; every
 * one with view_all), one found by its number, and the audit log — shared by
 * the budget and import controllers. Post-Budget (AnnotechERP 41).
 */
trait FindsBudgets
{
    protected function viewAll(): bool
    {
        return $this->caller()->can('postbudget.view_all');
    }

    /** @return list<string>|null the buyers this user reaches (null: every one) */
    protected function buyerScope(): ?array
    {
        $user = $this->caller()->auditUserId();

        return $user === null ? null : OrderScope::buyerIds($user, $this->viewAll());
    }

    protected function scoped(): Builder
    {
        $query = PsbBudget::query();
        $scope = $this->buyerScope();

        return $scope === null ? $query : $query->whereIn('buyer_id', $scope);
    }

    /** A budget by its number (PSB-CNA-1226-0001, a revision PSB-…-R1). */
    protected function find(string $label): PsbBudget
    {
        $rev = 0;
        if (preg_match('/^(.*)-R(\d+)$/', $label, $m)) {
            [$label, $rev] = [$m[1], (int) $m[2]];
        }

        return $this->scoped()->where('budget_no', $label)->where('revision_no', $rev)->first() ?? abort(404);
    }

    /** @param  array<string, array{0: mixed, 1: mixed}>  $changes */
    protected function log(PsbBudget $b, string $kind, array $changes, ?string $by): void
    {
        $batch = (string) Str::ulid();
        $base = ['company_id' => $b->company_id, 'subject' => 'BUDGET', 'subject_id' => $b->id, 'buyer_id' => $b->buyer_id, 'kind' => $kind, 'batch' => $batch, 'changed_by' => $by, 'changed_at' => now()];
        $rows = [];
        foreach ($changes as $key => [$old, $new]) {
            $rows[] = ['id' => (string) Str::ulid(), ...$base, 'column_key' => mb_substr((string) $key, 0, 64),
                'old_value' => $old === null ? null : mb_substr((string) $old, 0, 5000), 'new_value' => $new === null ? null : mb_substr((string) $new, 0, 5000)];
        }
        if ($rows === []) {
            $rows[] = ['id' => (string) Str::ulid(), ...$base, 'column_key' => null, 'old_value' => null, 'new_value' => null];
        }
        PsbChange::query()->insert($rows);
    }
}
