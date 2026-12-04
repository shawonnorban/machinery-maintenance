<?php

declare(strict_types=1);

namespace App\Shared\Formula;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A sheet's column totals (the SUM / AVG row over every filtered row) from
 * the rows' jsonb `values`, in one pass (2026-12-04). A row's values are
 * stored compressed; the old way — one `sum(case … "values"->key …)` per
 * column — opened each row once per column (Order Summary: about a second
 * for 1,740 orders and 21 totals). Here each row is opened once
 * (`jsonb_each`) and every total comes from that: about a tenth of the time,
 * the same figures. Only numbers count; a stray text value is skipped, as
 * Excel's SUBTOTAL skips text. Order Summary, the requisition sheet, Dev
 * Sample Status and Export Statement share it.
 */
final class JsonbTotals
{
    /**
     * @param  Builder  $query  the filtered rows (any select or order on it is dropped)
     * @param  Collection<int, object{key: string, kpi: string}>  $columns  the columns to total, each SUM or AVG
     * @return array<string, float|null> column key => total (null when no row holds a number there)
     */
    public static function of(Builder $query, Collection $columns): array
    {
        if ($columns->isEmpty()) {
            return [];
        }
        $table = $query->getModel()->getTable();
        $rows = $query->toBase()->reorder()->select("{$table}.values");
        $found = DB::query()->fromSub($rows, 'o')
            ->crossJoin(DB::raw('lateral jsonb_each(o."values") e'))
            ->whereIn('e.key', $columns->pluck('key')->all())
            ->whereRaw("jsonb_typeof(e.value) = 'number'")
            ->groupBy('e.key')
            ->selectRaw('e.key as k, sum((e.value)::text::numeric) as s, avg((e.value)::text::numeric) as a')
            ->get()->keyBy('k');
        $out = [];
        foreach ($columns as $c) {
            $hit = $found[$c->key] ?? null;
            $v = $hit === null ? null : ($c->kpi === 'AVG' ? $hit->a : $hit->s);
            $out[$c->key] = $v === null ? null : round((float) $v, 6);
        }

        return $out;
    }
}
