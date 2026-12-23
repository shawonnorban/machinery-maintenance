<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Support;

use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PreBudget\Models\PbBudget;
use App\Modules\PreBudget\Support\AccessoryReport;
use App\Modules\PreBudget\Support\BudgetReport;
use App\Shared\Formula\Formula;
use Illuminate\Database\Eloquent\Builder;

/**
 * Where a post-budget starts (user, 2026-12-07): an approved Pre-Budget —
 * its contract, buyer, styles and jobs, and each head's USD as the
 * Pre-Budget's Budget Report works them out (split to its requisitions, then
 * added up job by job). The post-budget may then add or drop styles and jobs
 * and change any amount; Accessories still come from the cost sheet import.
 * One post-budget per pre-budget.
 *
 * Heads: Yarn = Yarn Value; Woven Fabric = Woven Value; Knitting; Dyeing =
 * Dyeing + Yarn Dyeing; AOP; Embellishment = Embellishment + Badge; CM =
 * the Pre-Budget's CM (its "CM COST PER DOZEN" line) only — user, 2026-12-07:
 * CM is a value of its own, not "CM + Other Utilities" (what is left of the
 * Net FOB stays out; MATCHED shows it as the gap). Accessories: the import.
 */
final class PreBudgetSource
{
    /** The approved pre-budgets of the buyers given (null: every buyer). */
    public static function approved(?array $buyerIds): Builder
    {
        return PbBudget::query()->where('status', PbBudget::APPROVED)
            ->when($buyerIds !== null, fn ($q) => $q->whereIn('buyer_id', $buyerIds ?: ['-']));
    }

    /**
     * The approved pre-budgets for the picker, newest approval first, each
     * with the post-budget already made from it (if any).
     *
     * @return list<array<string, mixed>>
     */
    public static function options(?array $buyerIds): array
    {
        $budgets = self::approved($buyerIds)->with('requisitions:pb_requisitions.id,pb_requisitions.values')->latest('approved_at')->limit(1000)->get();
        // Used: a post-budget made from any revision of the same pre-budget (it follows the revisions, step 6).
        $used = PsbBudget::query()->join('pb_budgets as p', 'p.id', '=', 'psb_budgets.pre_budget_id')->whereIn('p.budget_no', $budgets->pluck('budget_no'))
            ->get(['p.budget_no as pre_no', 'psb_budgets.budget_no', 'psb_budgets.revision_no'])->keyBy('pre_no');

        return $budgets->map(fn (PbBudget $b) => [
            'budget_no' => $b->label(), 'buyer' => $b->buyer_name, 'buyer_id' => $b->buyer_id, 'contract_no' => $b->contract_no,
            // Styles, not requisition rows (one style has a row per part).
            'styles' => $b->requisitions->map(fn ($r) => mb_strtoupper(trim(Formula::text($r->values['style'] ?? ''))))->filter()->unique()->count(), 'approved_at' => $b->approved_at?->toIso8601String(),
            'post_budget' => isset($used[$b->budget_no]) ? $used[$b->budget_no]->label() : null,
        ])->values()->all();
    }

    /**
     * Approved pre-budgets with no post-budget from any of their revisions
     * (step 7): who, what and how long since the approval, longest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function awaiting(?array $buyerIds): array
    {
        $made = PsbBudget::query()->join('pb_budgets as p', 'p.id', '=', 'psb_budgets.pre_budget_id')->distinct()->pluck('p.budget_no')->all();
        $budgets = self::approved($buyerIds)->whereNotIn('budget_no', $made ?: ['-'])->with('requisitions:pb_requisitions.id,pb_requisitions.values')->orderBy('approved_at')->limit(1000)->get();
        $today = now('Asia/Dhaka')->startOfDay();

        return $budgets->map(fn (PbBudget $b) => [
            'budget_no' => $b->label(), 'buyer' => $b->buyer_name, 'contract_no' => $b->contract_no,
            'styles' => $b->requisitions->map(fn ($r) => mb_strtoupper(trim(Formula::text($r->values['style'] ?? ''))))->filter()->unique()->count(),
            'jobs' => $b->requisitions->map(fn ($r) => trim(Formula::text($r->values['job_no'] ?? '')))->filter()->unique()->values()->all(),
            'approved_at' => $b->approved_at?->toIso8601String(),
            'days' => $b->approved_at ? (int) $b->approved_at->setTimezone('Asia/Dhaka')->startOfDay()->diffInDays($today) : null,
        ])->values()->all();
    }

    /**
     * A pre-budget's jobs as a post-budget starts them: job, style, Qty, Value,
     * its Order Summary order, and each manual head's USD (Accessories: the
     * import, so not here).
     *
     * @return list<array<string, mixed>>
     */
    public static function jobs(PbBudget $b): array
    {
        // A style each (step 5b): its Job No if the pre-budget has one (then fixed), else typed in the post-budget;
        // rows given the same Job No become one job when saved. `pre_key` links the job back to this row.
        return array_values(array_map(fn ($j) => [
            'pre_key' => $j['key'], 'job_locked' => $j['job_no'] !== null,
            'job_no' => $j['job_no'], 'style' => $j['style'], 'os_order_id' => $j['os_order_id'], 'qty' => $j['qty'], 'fob_value' => $j['fob_value'],
            // A head the pre-budget has nothing on starts blank, not 0.
            'heads' => array_map(fn ($v) => abs($v) < 0.005 ? null : $v, array_intersect_key($j['heads'], array_flip(Heads::MANUAL))),
        ], self::figures($b)['jobs']));
    }

    /**
     * The heads each pre-budget row has a value on (user, 2026-12-23: a head
     * the pre-budget has nothing on takes no value in the post-budget).
     *
     * @param  array<string, mixed>|null  $snapshot
     * @return array<string, list<string>> pre key => manual heads with a value
     */
    public static function openHeads(?array $snapshot): array
    {
        $out = [];
        foreach ($snapshot['jobs'] ?? [] as $k => $r) {
            $out[$k] = array_values(array_filter(Heads::MANUAL, fn ($h) => abs((float) ($r['heads'][$h] ?? 0)) >= 0.005));
        }

        return $out;
    }

    /**
     * The pre-budget's figures as a post-budget keeps them (Pre vs Post, the
     * revise that follows a pre-budget's): each job's Qty, Value and every
     * head's USD — Accessories too, its BOM shared to the jobs by Order Qty —
     * and the BOM's items with their USD. Taken when the post-budget is made
     * (and again when it follows a revise), so the comparison never works the
     * whole pre-budget out again.
     *
     * @return array{pre_budget_no: string, revision_no: int, taken_at: string, jobs: array<string, array<string, mixed>>, items: array<string, array{name: string, usd: float}>}
     */
    public static function snapshot(PbBudget $b): array
    {
        $f = self::figures($b);

        return [
            'pre_budget_no' => $b->label(), 'revision_no' => (int) $b->revision_no, 'taken_at' => now()->toIso8601String(),
            'jobs' => array_map(fn ($j) => array_diff_key($j, ['os_order_id' => true, 'key' => true]), $f['jobs']), 'items' => $f['items'],
        ];
    }

    /**
     * A pre-budget row's key (step 5b): its style — one job may hold several
     * styles and the Job No often comes only after the order, so the style is
     * what stays the same from pre to post and from one revision to the next.
     * No style: its job.
     */
    public static function rowKey(?string $style, ?string $job): string
    {
        $s = mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', (string) $style)));

        return $s !== '' ? 'STYLE:'.$s : 'JOB:'.Contracts::jobKey($job);
    }

    /**
     * The pre rows a job came from, when it has no link yet (budgets made
     * before step 5b): the rows with its Job No, else those of its styles.
     *
     * @param  array<string, mixed>|null  $snapshot
     * @param  list<string>  $styles
     * @return list<string>
     */
    public static function match(?array $snapshot, ?string $job, array $styles): array
    {
        $rows = $snapshot['jobs'] ?? [];
        $jk = Contracts::jobKey($job);
        $byJob = $jk === '' ? [] : array_keys(array_filter($rows, fn ($r) => ! empty($r['job_no']) && in_array($jk, array_map(fn ($x) => Contracts::jobKey(trim($x)), explode(',', (string) $r['job_no'])), true)));
        if ($byJob !== []) {
            return array_values($byJob);
        }
        $want = array_map(fn ($s) => self::rowKey($s, null), $styles);

        return array_values(array_intersect(array_keys($rows), $want));
    }

    /** A job's key for matching pre and post (old NCL-26-00040 = 26NCL00040; no job: its style). */
    public static function key(?string $job, ?string $style = null): string
    {
        $k = Contracts::jobKey($job);

        return $k !== '' ? $k : 'STYLE:'.mb_strtoupper(trim((string) $style));
    }

    /**
     * Heads: Yarn = Yarn Value; Woven Fabric = Woven Value; Knitting; Dyeing =
     * Dyeing + Yarn Dyeing; AOP; Embellishment = Embellishment + Badge; CM;
     * Accessories = the BOM, shared by Order Qty.
     *
     * @return array{jobs: array<string, array<string, mixed>>, items: array<string, array{name: string, usd: float}>}
     */
    private static function figures(PbBudget $b): array
    {
        $orders = [];
        foreach ($b->requisitions()->orderBy('pb_requisitions.serial_no')->get(['pb_requisitions.id', 'pb_requisitions.os_order_id', 'pb_requisitions.values']) as $r) {
            $job = trim(Formula::text($r->values['job_no'] ?? ''));
            if ($job !== '' && $r->os_order_id && ! isset($orders[mb_strtoupper($job)])) {
                $orders[mb_strtoupper($job)] = $r->os_order_id;
            }
        }
        $jobs = [];
        foreach (BudgetReport::rows($b, collect()) as $row) {
            $job = trim((string) ($row['job_no'] ?? ''));
            $key = self::rowKey((string) ($row['style'] ?? ''), $job);
            $jobs[$key] ??= ['key' => $key, 'job_no' => $job ?: null, 'style' => $row['style'] ?? null, 'os_order_id' => $orders[mb_strtoupper($job)] ?? null, 'qty' => 0.0, 'fob_value' => 0.0, 'heads' => array_fill_keys(Heads::ALL, 0.0)];
            $j = &$jobs[$key];
            $j['qty'] += (float) $row['order_qty'];
            $j['fob_value'] += (float) $row['fob_value'];
            $j['heads'][Heads::YARN] += (float) $row['yarn_value'];
            $j['heads'][Heads::WOVEN] += (float) $row['woven_value'];
            $j['heads'][Heads::KNIT] += (float) $row['knitting'];
            $j['heads'][Heads::DYE] += (float) $row['dyeing'] + (float) $row['yarn_dyeing'];
            $j['heads'][Heads::AOP] += (float) $row['aop'];
            $j['heads'][Heads::EMB] += (float) $row['embellishment'] + (float) $row['badge'];
            $j['heads'][Heads::ACC] += (float) $row['accessories'];
            $j['heads'][Heads::CM] += (float) $row['cm'];
            if ($j['style'] === null && ! empty($row['style'])) {
                $j['style'] = $row['style'];
            }
            if ($j['job_no'] === null && $job !== '') {
                $j['job_no'] = $job;
            }
            unset($j);
        }
        $items = [];
        foreach (AccessoryReport::rows($b) as $r) {
            $k = AccSheet::squash($r['item']);
            $items[$k] ??= ['name' => $r['item'], 'usd' => 0.0];
            $items[$k]['usd'] += (float) $r['value'];
        }

        return [
            'jobs' => array_map(fn ($j) => ['qty' => round($j['qty'], 3), 'fob_value' => round($j['fob_value'], 2), 'heads' => array_map(fn ($v) => round($v, 2), $j['heads'])] + $j, $jobs),
            'items' => array_map(fn ($i) => ['name' => $i['name'], 'usd' => round($i['usd'], 2)], $items),
        ];
    }
}
