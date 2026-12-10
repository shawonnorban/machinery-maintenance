<?php

declare(strict_types=1);

namespace App\Modules\PreBudget\Support;

use App\Modules\PreBudget\Models\PbBudget;
use App\Modules\PreBudget\Models\PbRequisition;
use App\Shared\Formula\Formula;
use Illuminate\Support\Collection;

/**
 * Pre-Budget → Budget Report (user, 2026-11-29): every counted budget's
 * quantities and costs, down to its requisitions (styles), so they add up by
 * Factory, Budget, Style, Job No or Item.
 *
 * Which budgets: Approved by default; Pending / Draft / Returned only when
 * asked (a revised budget is REVISED, so it leaves at once and comes back
 * with its new numbers once approved again). Each budget's date is its
 * approval (Approved), its sending (Pending) or its making (Draft / Returned).
 *
 * A budget's costs are its sheet's (BudgetSheet::view), split to the
 * requisitions that carry them: a yarn / woven line's stock, purchase, excess
 * and value by each requisition's share of the line's Total Req; Knitting,
 * Dyeing, Yarn Dyeing and AOP by the share of the fabrication's kg;
 * Embellishment, Badge and CM by the share of the style's Order Qty;
 * Accessories from each style's BOM value, by the same share. Each order's
 * Order Qty and FOB Value is counted once (OrderLink::countOnce). Total Cost
 * is the sheet's: fabric + accessories + embellishment + badge (CM apart).
 * No profit (user, 2026-11-29: not wanted); instead the sheet's own last
 * lines: CM, All Utilities (Net FOB − Total Cost − CM) and the two together,
 * each also as a % of the Net FOB (the FOB less the budget's discount).
 */
final class BudgetReport
{
    public const STATUSES = [PbBudget::APPROVED, PbBudget::PENDING, PbBudget::DRAFT, PbBudget::RETURNED];

    /** The figures every row and group carries, in the report's column order. */
    public const FIGURES = [
        'order_qty', 'fob_value', 'required', 'from_stock', 'purchase', 'excess', 'yarn_value', 'excess_value', 'woven_value',
        'knitting', 'dyeing', 'yarn_dyeing', 'aop', 'accessories', 'embellishment', 'badge', 'total_cost', 'cm',
        'net_fob', 'utilities', 'cm_utilities',
    ];

    /** The report's figure columns, in order (Net FOB only shown when a budget has a discount; Woven Value when any woven). */
    public const COLUMNS = [
        'order_qty', 'fob_value', 'net_fob', 'required', 'from_stock', 'purchase', 'excess', 'yarn_value', 'excess_value', 'woven_value',
        'knitting', 'dyeing', 'yarn_dyeing', 'aop', 'accessories', 'embellishment', 'badge', 'total_cost',
        'cm', 'cm_pct', 'utilities', 'utilities_pct', 'cm_utilities', 'cm_utilities_pct',
    ];

    /** Shares of the Net FOB, worked out wherever figures are added up. */
    public const PERCENTS = ['cm_pct' => 'cm', 'utilities_pct' => 'utilities', 'cm_utilities_pct' => 'cm_utilities'];

    public const VIEWS = ['factory', 'budget', 'style', 'job', 'item'];

    /** The date a budget counts on, by its status. */
    public static function dateOf(PbBudget $b): ?string
    {
        $at = match ($b->status) {
            PbBudget::APPROVED => $b->approved_at,
            PbBudget::PENDING => $b->submitted_at,
            default => $b->created_at,
        };

        return $at?->setTimezone('Asia/Dhaka')->toDateString();
    }

    /**
     * One row per requisition of the budget, with its share of every figure.
     *
     * @param  Collection<string, string>  $factories  code => name
     * @return list<array<string, mixed>>
     */
    public static function rows(PbBudget $b, Collection $factories): array
    {
        $reqs = $b->requisitions()->orderBy('serial_no')->get();
        if ($reqs->isEmpty()) {
            return [];
        }
        $counted = OrderLink::countOnce($reqs)->keyBy('id');
        $view = (new BudgetSheet)->view($b);
        $bySerial = $reqs->keyBy('serial_no');
        $num = fn (PbRequisition $r, string $k) => Formula::num($r->values[$k] ?? null) ?? 0.0;
        $qtyOf = fn (PbRequisition $r) => $num($counted[$r->id], 'order_qty');

        $out = [];
        foreach ($reqs as $r) {
            $out[$r->id] = array_fill_keys(self::FIGURES, 0.0);
            $out[$r->id]['order_qty'] = $qtyOf($r);
            $out[$r->id]['fob_value'] = $num($counted[$r->id], 'fob_value');
        }
        // Splits an amount over requisitions by their weights (evenly when every weight is 0).
        $spread = function (Collection $rows, callable $weight, array $amounts) use (&$out): void {
            if ($rows->isEmpty()) {
                return;
            }
            $weights = $rows->mapWithKeys(fn (PbRequisition $r) => [$r->id => max(0.0, (float) $weight($r))]);
            $sum = $weights->sum();
            foreach ($rows as $r) {
                $share = $sum > 0 ? $weights[$r->id] / $sum : 1 / $rows->count();
                foreach ($amounts as $k => $v) {
                    $out[$r->id][$k] += $v * $share;
                }
            }
        };

        foreach (BudgetSheet::SECTIONS as $section) {
            foreach ($view['sections'][$section]['lines'] as $l) {
                $rows = collect($l['requisitions'])->map(fn ($sn) => $bySerial->get($sn))->filter()->values();
                $excess = max(0.0, (float) $l['excess']);
                $value = (float) $l['value'] + (float) $l['stock_value'] + (float) $l['short_value'];
                $spread($rows, fn ($r) => $num($r, 'total_req'), $section === 'YARN'
                    ? ['required' => $l['total_req'], 'from_stock' => $l['stock_qty'], 'purchase' => $l['pi_qty'], 'excess' => $excess, 'yarn_value' => $value, 'excess_value' => $excess * (float) ($l['price'] ?? 0)]
                    : ['woven_value' => $value]);
            }
        }
        $knit = $reqs->where('entry_type', 'KNIT');
        foreach ($view['costing']['fabrics'] as $f) {
            $rows = $knit->filter(fn ($r) => trim(Formula::text($r->values['fabrication'] ?? '')) === $f['fabrication'])->values();
            $spread($rows, fn ($r) => $num($r, 'total_req'), ['knitting' => $f['knit_usd'], 'dyeing' => $f['dye_usd'], 'yarn_dyeing' => $f['yarn_dye_usd'], 'aop' => $f['aop_usd']]);
        }
        $byStyle = $reqs->groupBy(fn ($r) => trim(Formula::text($r->values['style'] ?? '')));
        foreach ($view['costing']['styles'] as $s) {
            $spread(($byStyle[$s['style']] ?? collect())->values(), $qtyOf, ['embellishment' => $s['emb_usd'], 'badge' => $s['badge_usd'], 'cm' => $s['cm_usd']]);
        }
        foreach ((new BomSheet)->summary($b, $reqs)['boms'] as $bom) {
            foreach ($bom['styles'] as $s) {
                $spread(($byStyle[$s['style']] ?? collect())->values(), $qtyOf, ['accessories' => $s['value']]);
            }
        }

        $date = self::dateOf($b);
        $rows = [];
        foreach ($reqs as $r) {
            $f = $out[$r->id];
            $f['total_cost'] = $f['yarn_value'] + $f['woven_value'] + $f['knitting'] + $f['dyeing'] + $f['yarn_dyeing'] + $f['aop'] + $f['accessories'] + $f['embellishment'] + $f['badge'];
            $f['net_fob'] = $f['fob_value'] * (1 - ((float) $b->discount_percent) / 100);
            $f['utilities'] = $f['net_fob'] - $f['total_cost'] - $f['cm'];
            $f['cm_utilities'] = $f['cm'] + $f['utilities'];
            $v = $r->values ?? [];
            $code = trim(Formula::text($v['factory'] ?? ''));
            $rows[] = [
                'budget_no' => $b->label(), 'status' => $b->status, 'date' => $date,
                'factory' => $code === '' ? null : ($factories[$code] ?? $code),
                'buyer' => $b->buyer_name ?: (trim(Formula::text($v['buyer'] ?? '')) ?: null),
                'style' => trim(Formula::text($v['style'] ?? '')) ?: null,
                'job_no' => trim(Formula::text($v['job_no'] ?? '')) ?: null,
                'item' => trim(Formula::text($v['item'] ?? '')) ?: null,
                'shipment' => BudgetSheet::deliveryOf($r) ?: null,
            ] + $f;
        }

        return $rows;
    }

    /**
     * The rows added up under one heading: a factory, a budget, a style, a job
     * or an item, with how many budgets and styles each holds.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function group(array $rows, string $by): array
    {
        $key = fn (array $r) => match ($by) {
            'factory' => $r['factory'] ?? '—',
            'budget' => $r['budget_no'],
            'style' => ($r['style'] ?? '—').'|'.$r['budget_no'],
            'job' => $r['job_no'] ?? '—',
            default => $r['item'] ?? '—',
        };
        $groups = [];
        foreach ($rows as $r) {
            $groups[$key($r)][] = $r;
        }
        $join = fn (array $g, string $k) => implode(', ', array_values(array_unique(array_filter(array_column($g, $k), fn ($v) => $v !== null && $v !== '')))) ?: null;
        $out = [];
        foreach ($groups as $g) {
            $first = $g[0];
            $row = [
                'factory' => $join($g, 'factory'), 'buyer' => $join($g, 'buyer'), 'budget_no' => $join($g, 'budget_no'),
                'style' => $join($g, 'style'), 'job_no' => $join($g, 'job_no'), 'item' => $join($g, 'item'),
                'status' => $join($g, 'status'), 'date' => $first['date'], 'shipment' => $join($g, 'shipment'),
                'budgets' => count(array_unique(array_column($g, 'budget_no'))),
                'styles' => count(array_unique(array_map(fn ($r) => ($r['style'] ?? '').'|'.$r['budget_no'], $g))),
            ];
            foreach (self::FIGURES as $f) {
                $row[$f] = round(array_sum(array_column($g, $f)), $f === 'order_qty' ? 2 : ($f === 'required' || $f === 'from_stock' || $f === 'purchase' || $f === 'excess' ? 3 : 2));
            }
            $out[] = self::percents($row);
        }
        usort($out, fn ($a, $b) => strnatcasecmp((string) ($a[$by === 'job' ? 'job_no' : ($by === 'budget' ? 'budget_no' : $by)] ?? ''), (string) ($b[$by === 'job' ? 'job_no' : ($by === 'budget' ? 'budget_no' : $by)] ?? '')));

        return $out;
    }

    /** @param  list<array<string, mixed>>  $rows  @return array<string, float> */
    public static function totals(array $rows): array
    {
        $t = [];
        foreach (self::FIGURES as $f) {
            $t[$f] = round(array_sum(array_column($rows, $f)), 2);
        }

        return self::percents($t);
    }

    /** @param  array<string, mixed>  $row  @return array<string, mixed> */
    private static function percents(array $row): array
    {
        foreach (self::PERCENTS as $pct => $of) {
            $row[$pct] = $row['net_fob'] > 0 ? round($row[$of] / $row['net_fob'] * 100, 2) : null;
        }

        return $row;
    }
}
