<?php

declare(strict_types=1);

namespace App\Modules\PreBudget\Support;

use App\Modules\PreBudget\Models\PbBudget;
use App\Modules\PreBudget\Models\PbRequisition;
use App\Shared\Formula\Formula;
use Illuminate\Support\Collection;

/**
 * Pre-Budget → Reports → Yarn Report, Short Purchase and Excess Purchase
 * (user, 2026-11-29), all from the budgets' yarn and woven lines
 * (BudgetSheet::view).
 *
 * Yarn Report: each knit yarn line split to its requisitions by their share of
 * the line's Total Req (a line's requisitions may differ in yarn type, GSM or
 * fabric type), so it adds up by Yarn Count, Composition, Yarn Type, GSM or
 * Fabric Type. Short / Excess Purchase: one row per yarn or woven line whose
 * stock + purchase falls short of, or passes, its Total Req.
 */
final class YarnReport
{
    public const VIEWS = ['yarn_count', 'composition', 'yarn_type', 'gsm', 'fabric_type'];

    public const FIGURES = ['required', 'from_stock', 'need', 'purchase', 'diff', 'stock_value', 'main_value', 'pi_value', 'excess_value', 'short_value', 'pi_total'];

    /**
     * The budget's knit yarn lines, one row per line and requisition with its share.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(PbBudget $b, array $view): array
    {
        $reqs = $b->requisitions()->get()->keyBy('serial_no');
        $num = fn (PbRequisition $r, string $k) => Formula::num($r->values[$k] ?? null) ?? 0.0;
        $text = fn (PbRequisition $r, string $k) => trim(Formula::text($r->values[$k] ?? '')) ?: null;
        $out = [];
        foreach ($view['sections']['YARN']['lines'] as $l) {
            $rows = collect($l['requisitions'])->map(fn ($sn) => $reqs->get($sn))->filter()->values();
            $sum = $rows->sum(fn ($r) => max(0.0, $num($r, 'total_req')));
            $price = (float) ($l['price'] ?? 0);
            $diff = (float) $l['excess'];
            $whole = [
                'required' => (float) $l['total_req'], 'from_stock' => (float) $l['stock_qty'], 'need' => (float) $l['need_to_purchase'],
                'purchase' => (float) $l['pi_qty'], 'diff' => $diff, 'stock_value' => (float) $l['stock_value'],
                'main_value' => (float) $l['need_to_purchase'] * $price, 'pi_value' => (float) $l['value'],
                'excess_value' => max(0.0, $diff) * $price, 'short_value' => (float) $l['short_value'],
            ];
            $whole['pi_total'] = $whole['pi_value'] + $whole['short_value'];
            foreach ($rows as $r) {
                $share = $sum > 0 ? max(0.0, $num($r, 'total_req')) / $sum : 1 / max(1, $rows->count());
                $row = [
                    'budget_no' => $b->label(), 'style' => $text($r, 'style'), 'price' => $l['price'],
                    'yarn_count' => $l['yarn_count'] ?: null, 'composition' => $l['composition'] ?: null,
                    'yarn_type' => $text($r, 'yarn_type'), 'gsm' => $text($r, 'gsm'), 'fabric_type' => $text($r, 'fabric_type'),
                    'buyer' => $b->buyer_name,
                ];
                foreach (self::FIGURES as $f) {
                    $row[$f] = $whole[$f] * $share;
                }
                $out[] = $row;
            }
        }

        return $out;
    }

    /** @param  list<array<string, mixed>>  $rows  @return list<array<string, mixed>> */
    public static function group(array $rows, string $by): array
    {
        $groups = [];
        foreach ($rows as $r) {
            $groups[(string) ($r[$by] ?? '—')][] = $r;
        }
        $out = [];
        foreach ($groups as $key => $g) {
            $row = [$by => $key === '' ? '—' : $key, 'budgets' => count(array_unique(array_column($g, 'budget_no'))),
                'styles' => count(array_unique(array_map(fn ($r) => ($r['style'] ?? '').'|'.$r['budget_no'], $g)))];
            foreach (self::FIGURES as $f) {
                $row[$f] = round(array_sum(array_column($g, $f)), in_array($f, ['required', 'from_stock', 'need', 'purchase', 'diff'], true) ? 3 : 2);
            }
            $out[] = self::derived($row);
        }
        usort($out, fn ($a, $b) => strnatcasecmp((string) $a[$by], (string) $b[$by]));

        return $out;
    }

    /** @param  list<array<string, mixed>>  $rows  @return array<string, mixed> */
    public static function totals(array $rows): array
    {
        $t = [];
        foreach (self::FIGURES as $f) {
            $t[$f] = round(array_sum(array_column($rows, $f)), 2);
        }

        return self::derived($t);
    }

    /** Excess % of the Total Req and the average price of what is bought. */
    private static function derived(array $row): array
    {
        $row['diff_pct'] = $row['required'] > 0 ? round($row['diff'] / $row['required'] * 100, 2) : null;
        $row['avg_price'] = $row['purchase'] > 0 ? round($row['pi_value'] / $row['purchase'], 4) : null;

        return $row;
    }

    /**
     * Short (`short`) or excess (`excess`) lines of a budget, yarn and woven.
     *
     * @param  Collection<string, string>  $users  id => name
     * @return list<array<string, mixed>>
     */
    public static function purchases(PbBudget $b, array $view, string $kind, Collection $users): array
    {
        $styleOf = $b->requisitions()->get()->mapWithKeys(fn (PbRequisition $r) => [$r->serial_no => trim(Formula::text($r->values['style'] ?? ''))]);
        $out = [];
        foreach (BudgetSheet::SECTIONS as $section) {
            foreach ($view['sections'][$section]['lines'] as $l) {
                $diff = (float) $l['excess'];
                if ($kind === 'short' ? $diff >= -0.0005 : $diff <= 0.0005) {
                    continue;
                }
                $price = $l['price'] === null ? null : (float) $l['price'];
                $out[] = [
                    'budget_no' => $b->label(), 'buyer' => $b->buyer_name, 'status' => $b->status, 'type' => $section,
                    'styles' => implode(', ', array_values(array_unique(array_filter(array_map(fn ($sn) => $styleOf[$sn] ?? '', $l['requisitions']))))) ?: null,
                    'yarn_count' => $section === 'YARN' ? $l['yarn_count'] : $l['fabrication'],
                    'composition' => $l['composition'], 'fabric_type' => $section === 'YARN' ? implode(', ', $l['fabric_types']) : $l['style'],
                    'unit' => $section === 'YARN' ? 'kg' : 'yds',
                    'need' => (float) $l['need_to_purchase'], 'purchase' => (float) $l['pi_qty'], 'qty' => round(abs($diff), 3),
                    'action' => $kind === 'short' ? $l['shortage_action'] : null, 'price' => $price,
                    'value' => $kind === 'short' ? (float) $l['short_value'] : round($diff * ($price ?? 0), 2),
                    'updated_at' => $b->updated_at?->toIso8601String(), 'by' => $users[$b->updated_by] ?? null,
                ];
            }
        }

        return $out;
    }
}
