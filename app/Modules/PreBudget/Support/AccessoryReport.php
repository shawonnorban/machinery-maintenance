<?php

declare(strict_types=1);

namespace App\Modules\PreBudget\Support;

use App\Modules\PreBudget\Models\PbBudget;
use App\Shared\Formula\Formula;

/**
 * Pre-Budget → Reports → Accessories Report (user, 2026-11-29): every line of
 * the counted budgets' BOMs (BomSheet) — its style, item, supplier and value —
 * added up by Style, Item, Supplier or Buyer, and a Style × Item table.
 */
final class AccessoryReport
{
    public const VIEWS = ['style', 'item', 'supplier', 'buyer'];

    /** @return list<array<string, mixed>> one row per BOM line */
    public static function rows(PbBudget $b): array
    {
        $out = [];
        foreach ((new BomSheet)->summary($b)['boms'] as $bom) {
            foreach ($bom['styles'] as $s) {
                foreach ($s['lines'] as $l) {
                    $out[] = [
                        'budget_no' => $b->label(), 'buyer' => $b->buyer_name, 'bom_no' => $bom['bom_no'], 'style' => $s['style'],
                        'order_qty' => (float) ($s['order_qty'] ?? 0), 'style_value' => (float) ($s['style_value'] ?? 0),
                        'item' => trim(Formula::text($l['item'] ?? '')) ?: '—', 'supplier' => trim(Formula::text($l['supplier'] ?? '')) ?: '—',
                        'value' => Formula::num($l[BomCatalog::VALUE] ?? null) ?? 0.0,
                    ];
                }
            }
        }

        return $out;
    }

    /** @param  list<array<string, mixed>>  $rows  @return list<array<string, mixed>> */
    public static function group(array $rows, string $by): array
    {
        $groups = [];
        foreach ($rows as $r) {
            $groups[$by === 'style' ? $r['style'].'|'.$r['budget_no'] : (string) $r[$by]][] = $r;
        }
        $out = [];
        foreach ($groups as $g) {
            // A style's Order Qty and FOB Value once, however many lines it has.
            $styles = [];
            foreach ($g as $r) {
                $styles[$r['style'].'|'.$r['budget_no']] = [$r['order_qty'], $r['style_value']];
            }
            $qty = array_sum(array_column($styles, 0));
            $styleValue = array_sum(array_column($styles, 1));
            $value = round(array_sum(array_column($g, 'value')), 2);
            $join = fn (string $k) => implode(', ', array_values(array_unique(array_column($g, $k))));
            $out[] = [
                'style' => $join('style'), 'budget_no' => $join('budget_no'), 'buyer' => $join('buyer'), 'item' => $join('item'), 'supplier' => $join('supplier'),
                'styles' => count($styles), 'items' => count(array_unique(array_column($g, 'item'))), 'suppliers' => count(array_unique(array_column($g, 'supplier'))),
                'order_qty' => round($qty, 2), 'style_value' => round($styleValue, 2), 'value' => $value,
                'cost_pc' => $by === 'style' && $qty > 0 ? round($value / $qty, 4) : null,
                'acc_pct' => in_array($by, ['style', 'buyer'], true) && $styleValue > 0 ? round($value / $styleValue * 100, 2) : null,
            ];
        }
        $key = $by === 'style' ? 'style' : $by;
        usort($out, fn ($a, $b) => $by === 'style' ? strnatcasecmp($a[$key], $b[$key]) : $b['value'] <=> $a['value']);

        return $out;
    }

    /**
     * Style × Item: a row per style, a column per item, the value in each cell.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{items: list<string>, rows: list<array<string, mixed>>}
     */
    public static function matrix(array $rows): array
    {
        $items = array_values(array_unique(array_column($rows, 'item')));
        sort($items, SORT_NATURAL | SORT_FLAG_CASE);
        $by = [];
        foreach ($rows as $r) {
            $k = $r['style'].'|'.$r['budget_no'];
            $by[$k] ??= ['style' => $r['style'], 'budget_no' => $r['budget_no'], 'cells' => [], 'value' => 0.0];
            $by[$k]['cells'][$r['item']] = round(($by[$k]['cells'][$r['item']] ?? 0) + $r['value'], 2);
            $by[$k]['value'] = round($by[$k]['value'] + $r['value'], 2);
        }
        $out = array_values($by);
        usort($out, fn ($a, $b) => strnatcasecmp($a['style'], $b['style']));

        return ['items' => $items, 'rows' => $out];
    }
}
