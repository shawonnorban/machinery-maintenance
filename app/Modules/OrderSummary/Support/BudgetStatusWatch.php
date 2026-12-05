<?php

declare(strict_types=1);

namespace App\Modules\OrderSummary\Support;

use App\Modules\OrderSummary\Models\OsChange;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Budget Status as a column that can be mailed (user, 2026-12-05: every
 * Order Summary column). The status is worked out from Pre-Budget each time
 * (OrderStatus), never stored, so no save of the order changes it. Every
 * minute (with the edit mail's run) each order's status now is set against
 * the one it was last seen with (`os_status_seen`); a change is logged as an
 * EDIT of `budget_status` — in the update log and the timed edit mail. The first look at a company only notes what is
 * there: nothing is logged for statuses that were already so.
 */
final class BudgetStatusWatch
{
    /** @return int orders whose status changed */
    public static function sweep(string $companyId): int
    {
        $now = DB::table('os_orders')->where('company_id', $companyId)->whereNull('deleted_at')
            ->selectRaw('id, buyer_id, '.OrderStatus::sql().' as s')->get();
        $seen = DB::table('os_status_seen')->where('company_id', $companyId)->pluck('status', 'order_id');
        $first = $seen->isEmpty();
        $at = now();
        $batch = (string) Str::ulid();
        $logs = [];
        $upserts = [];
        foreach ($now as $o) {
            $known = $seen->has($o->id);
            $was = $known ? $seen[$o->id] : null;
            if ($known && $was === $o->s) {
                continue;
            }
            $upserts[] = ['order_id' => $o->id, 'company_id' => $companyId, 'status' => $o->s, 'seen_at' => $at];
            // A new order seen with no status yet is just noted; one already holding a status is a change from blank.
            if ($first || (! $known && $o->s === null)) {
                continue;
            }
            $logs[] = [
                'id' => (string) Str::ulid(), 'company_id' => $companyId, 'order_id' => $o->id, 'buyer_id' => $o->buyer_id, 'kind' => 'EDIT',
                'column_key' => OrderStatus::KEY, 'old_value' => $was, 'new_value' => $o->s,
                'batch' => $batch, 'changed_by' => null, 'changed_at' => $at, 'mailed_at' => null,
            ];
        }
        foreach (array_chunk($upserts, 500) as $chunk) {
            DB::table('os_status_seen')->upsert($chunk, ['order_id'], ['status', 'seen_at']);
        }
        foreach (array_chunk($logs, 500) as $chunk) {
            OsChange::query()->insert($chunk);
        }
        if ($logs !== []) {
            OsCache::bump($companyId); // the list's header filter on Budget Status counts again
        }

        return count($logs);
    }
}
