<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Support;

use App\Modules\OrderSummary\Models\OsOrder;
use App\Modules\OrderSummary\Support\OrderScope;
use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PostBudget\Models\PsbBudgetJob;
use Illuminate\Database\Eloquent\Builder;

/**
 * Order Summary's contracts and their jobs, as the post-budget screen picks
 * them (plan 2026-12-06): every order of the user's buyers carrying the
 * Commercial Contract Number — not a DROPPED or cancelled one — with its
 * Job No, style, Quantity (PCS) and FOB Value. A contract that is not in
 * Order Summary is typed by hand on the screen.
 */
final class Contracts
{
    /** Order Types that never get a post-budget. */
    public const CLOSED_TYPES = ['DROPPED', 'Cancelled', 'Cancelled + Liability'];

    /** The orders a user reaches: their buyers' (and the rows they entered); null buyers = every order. */
    public static function orders(?string $userId, bool $viewAll): Builder
    {
        $query = OsOrder::query()->whereRaw("coalesce(\"values\"->>'order_type', '') <> all(?::text[])", ['{'.implode(',', array_map(fn ($v) => '"'.$v.'"', self::CLOSED_TYPES)).'}']);
        $buyers = $userId === null ? null : OrderScope::buyerIds($userId, $viewAll);
        if ($buyers !== null) {
            $query->where(fn ($q) => $q->whereIn('buyer_id', $buyers)->orWhere('created_by', $userId));
        }

        return $query;
    }

    /**
     * A job number as the company writes it now (26NCL00040: year, factory,
     * five-digit serial — Job No format 2026-11-22): the old NCL-26-00040,
     * "NCL-26 -00204" or NCL/26/40 of the cost sheets come out the same, so a
     * sheet's job finds its Order Summary order and budget job.
     */
    public static function jobKey(?string $job): string
    {
        $s = mb_strtoupper((string) preg_replace('/\s+/u', '', (string) $job));
        if (preg_match('/^([A-Z]{2,6})[-\/](\d{2})[-\/](\d{1,6})\.?$/', $s, $m)) {
            return sprintf('%s%s%05d', $m[2], $m[1], (int) $m[3]);
        }

        return rtrim($s, '.');
    }

    /** A cell's values as a trimmed list (Order Summary keeps list columns as arrays, old rows as text). @return list<string> */
    public static function list(mixed $raw): array
    {
        $items = is_array($raw) ? $raw : (($raw === null || $raw === '') ? [] : [$raw]);

        return array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), $items), fn ($v) => $v !== '')));
    }

    /**
     * The contracts of the orders a user reaches, with their buyer and number
     * of orders, newest order first.
     *
     * @return list<array{contract_no: string, buyer: ?string, buyer_id: ?string, orders: int}>
     */
    public static function options(?string $userId, bool $viewAll): array
    {
        $cells = self::orders($userId, $viewAll)
            ->selectRaw("id, buyer_id, serial_no, \"values\"->'commercial_contract_number' as cc, \"values\"->>'buyer' as buyer")->toBase()->get();
        $out = [];
        foreach ($cells as $c) {
            foreach (self::list(json_decode((string) $c->cc, true)) as $no) {
                $key = mb_strtoupper($no);
                if (! isset($out[$key])) {
                    $out[$key] = ['contract_no' => $no, 'buyer' => $c->buyer, 'buyer_id' => $c->buyer_id, 'orders' => 0, 'serial' => 0];
                }
                $out[$key]['orders']++;
                $out[$key]['serial'] = max($out[$key]['serial'], (int) $c->serial_no);
            }
        }
        usort($out, fn ($a, $b) => $b['serial'] <=> $a['serial']);

        return array_map(fn ($o) => array_diff_key($o, ['serial' => 1]), array_values($out));
    }

    /**
     * The orders carrying a contract number (matched ignoring case), one
     * option per order, with the open post-budget its job is in already.
     *
     * @return list<array<string, mixed>>
     */
    public static function jobs(string $contract, ?string $userId, bool $viewAll, ?string $exceptBudgetId = null): array
    {
        $needle = mb_strtoupper(trim($contract));
        $orders = self::orders($userId, $viewAll)
            ->whereRaw("upper(\"values\"->>'commercial_contract_number') like ?", ['%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $needle).'%'])
            ->orderBy('serial_no')->get(['id', 'serial_no', 'buyer_id', 'values'])
            ->filter(fn (OsOrder $o) => in_array($needle, array_map('mb_strtoupper', self::list($o->values['commercial_contract_number'] ?? null)), true))
            ->values();
        $taken = self::takenJobs($orders->map(fn (OsOrder $o) => self::list($o->values['job_no'] ?? null)[0] ?? null)->filter()->all(), $exceptBudgetId);

        return $orders->map(function (OsOrder $o) use ($taken) {
            $v = $o->values ?? [];
            $job = self::list($v['job_no'] ?? null)[0] ?? null;

            return [
                'os_order_id' => $o->id, 'ssl' => $o->serial_no, 'job_no' => $job, 'style' => self::list($v['style_number_name'] ?? null)[0] ?? null,
                'qty' => (float) ($v['quantity_pcs'] ?? 0), 'fob_value' => (float) ($v['fob_value'] ?? 0),
                'buyer_id' => $o->buyer_id, 'buyer' => $v['buyer'] ?? null, 'factory' => $v['factory'] ?? null, 'order_type' => $v['order_type'] ?? null,
                'in_budget' => $job !== null ? ($taken[mb_strtoupper($job)] ?? null) : null,
            ];
        })->all();
    }

    /**
     * The open post-budget each job is in (a job sits in one at a time).
     *
     * @param  list<string>  $jobNos
     * @return array<string, string> upper job no => budget label
     */
    public static function takenJobs(array $jobNos, ?string $exceptBudgetId = null): array
    {
        if ($jobNos === []) {
            return [];
        }
        $upper = array_values(array_unique(array_map(fn ($j) => mb_strtoupper(trim((string) $j)), $jobNos)));

        return PsbBudgetJob::query()->whereRaw('upper(job_no) = any(?::text[])', ['{'.implode(',', array_map(fn ($v) => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"', $upper)).'}'])
            ->whereHas('budget', fn ($q) => $q->where('status', PsbBudget::OPEN)->when($exceptBudgetId, fn ($w) => $w->whereKeyNot($exceptBudgetId)))
            ->with('budget:id,budget_no,revision_no')->get()
            ->mapWithKeys(fn (PsbBudgetJob $j) => [mb_strtoupper($j->job_no) => $j->budget->label()])->all();
    }
}
