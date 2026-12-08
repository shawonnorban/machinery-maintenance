<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Support;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Reads a merchandiser's accessories cost sheet (Norban's lot sheets, plan
 * 2026-12-06 §3): the heading row (row 4 in every sheet seen, found by its
 * "Acc. Name" heading), each column matched to a field by its heading — the
 * 46 layouts seen name the same columns differently and in another order —,
 * then the jobs: a job's number, style and quantities sit on its first row,
 * its accessory items on the rows under it, and a "Total Qty" row closes it.
 * Columns between Total Value and Total Purchase whose heading is a PI number
 * hold what was issued on that PI. Values are the workbook's own (the cached
 * result of a formula — its links to other books are never followed).
 */
final class AccSheet
{
    /** The fields a column can be, in the preview's order. */
    public const FIELDS = ['job_no', 'style', 'order_qty', 'excess_qty', 'fob_price', 'fob_value', 'category', 'item', 'supplier', 'nominated', 'unit', 'consumption', 'rate', 'cost_pc', 'cost_dz', 'acc_pct', 'remarks', 'total_value', 'total_purchase', 'diff'];

    public const IGNORE = 'IGNORE';

    /** Heading (squashed) → field, as the 100 sheets of the 22 Norban files name them. */
    private const EXACT = [
        'job list' => 'job_no', 'job' => 'job_no', 'job no' => 'job_no', 'job no.' => 'job_no', 'job list no' => 'job_no',
        'style no.' => 'style', 'style no' => 'style', 'style' => 'style', 'style no. and po' => 'style', 'style no and po' => 'style',
        'order quantity' => 'order_qty', 'order qty' => 'order_qty',
        'price' => 'fob_price', 'fob price' => 'fob_price', 'value' => 'fob_value', 'fob value' => 'fob_value',
        'acessories item' => 'category', 'accessories item' => 'category', 'trims items' => 'category', 'trims item' => 'category',
        'acc. name' => 'item', 'acc.name' => 'item', 'acc name' => 'item', 'accessories name' => 'item', 'item name' => 'item',
        'supplier' => 'supplier', 'unit' => 'unit', 'uom' => 'unit', 'item code' => 'item',
        'cons./pcs garments' => 'consumption', 'cons/pcs garments' => 'consumption', 'cons./pc garment' => 'consumption', 'consumption' => 'consumption',
        'unit price/item' => 'rate', 'unit price /item' => 'rate',
        'rate for accessories item' => 'rate', 'rate for accessories' => 'rate', 'rate' => 'rate',
        'cost per pc garment' => 'cost_pc', 'cost/pc garments' => 'cost_pc', 'cost/pc garment' => 'cost_pc', 'cost per pc garments' => 'cost_pc',
        'cost per doz garments' => 'cost_dz', 'cost/dz garments' => 'cost_dz', 'cost per dz garments' => 'cost_dz', 'cost per doz garment' => 'cost_dz',
        'remarks' => 'remarks', 'total value' => 'total_value',
        'total purchase' => 'total_purchase', 'total usd.' => 'total_purchase', 'total usd' => 'total_purchase',
        'balance usd' => 'diff',
    ];

    /** The headings that mark the accessories heading row. */
    private const ITEM_HEADINGS = ['acc. name', 'acc.name', 'acc name', 'accessories name', 'acessories item', 'accessories item', 'trims items', 'trims item'];

    public static function squash(mixed $v): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower(str_replace(["\r", "\n"], ' ', (string) $v))));
    }

    /** A heading's field by the known names (null: none). */
    public static function guess(string $heading): ?string
    {
        $h = self::squash($heading);
        if ($h === '') {
            return null;
        }
        if (isset(self::EXACT[$h])) {
            return self::EXACT[$h];
        }

        return match (true) {
            (bool) preg_match('/^order qty.*%/u', $h) => 'excess_qty',
            (bool) preg_match('/^buyer n[io]minated/u', $h) => 'nominated',
            (bool) preg_match('/^accessories cost \(%\)/u', $h) => 'acc_pct',
            (bool) preg_match('/^diff/u', $h) => 'diff',
            (bool) preg_match('/^(cost per do?z|item price\s*\/\s*dz)/u', $h) => 'cost_dz',
            (bool) preg_match('/^item cost\s*\/\s*(pack|pc)/u', $h) => 'cost_pc',
            (bool) preg_match('/^unit price\s*\/\s*pc$/u', $h) => 'unit_price',
            default => null,
        };
    }

    /**
     * The workbook's visible sheets with their heading row, when they look
     * like an accessories sheet (only the first rows are read).
     *
     * @return list<array{name: string, heading_row: ?int, rows: int}>
     */
    public static function sheets(string $path): array
    {
        $reader = IOFactory::createReader('Xlsx');
        $info = collect($reader->listWorksheetInfo($path))->keyBy('worksheetName');
        $reader->setReadDataOnly(true);
        $reader->setReadFilter(new class implements IReadFilter
        {
            public function readCell($columnAddress, $row, $worksheetName = ''): bool
            {
                return $row <= 10;
            }
        });
        $book = $reader->load($path);
        $out = [];
        foreach ($book->getWorksheetIterator() as $ws) {
            if ($ws->getSheetState() !== Worksheet::SHEETSTATE_VISIBLE) {
                continue;
            }
            $out[] = ['name' => $ws->getTitle(), 'heading_row' => self::headingRow($ws), 'rows' => (int) ($info[$ws->getTitle()]['totalRows'] ?? 0)];
        }
        $book->disconnectWorksheets();

        return $out;
    }

    private static function headingRow(Worksheet $ws): ?int
    {
        $last = min(10, $ws->getHighestRow());
        for ($r = 1; $r <= $last; $r++) {
            foreach ($ws->getRowIterator($r, $r)->current()->getCellIterator() as $cell) {
                if (in_array(self::squash(self::value($cell)), self::ITEM_HEADINGS, true)) {
                    return $r;
                }
            }
        }

        return null;
    }

    /** A cell's value: a formula's cached result (its links are never followed). */
    private static function value(\PhpOffice\PhpSpreadsheet\Cell\Cell $cell): mixed
    {
        $v = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
        if ($v instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) {
            $v = $v->getPlainText();
        }

        return is_string($v) && str_starts_with($v, '#') ? null : $v; // #REF!, #DIV/0!
    }

    private static function num(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        $s = str_replace([',', '$', ' '], '', trim((string) $v));

        return is_numeric($s) ? (float) $s : null;
    }

    private static function text(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        if (is_float($v) && floor($v) === $v) {
            $v = (int) $v;
        }
        $s = trim((string) preg_replace('/\s+/u', ' ', (string) $v));

        return $s === '' ? null : $s;
    }

    /**
     * One sheet read: its headings, the column of each field (remembered
     * company matches and the user's own choices over the known names), the
     * PI columns, the jobs with their items, and the sheet's own totals.
     *
     * @param  array<string, string>  $remembered  squashed heading => field
     * @param  array<string, string>  $chosen  column letter => field (or IGNORE)
     * @return array<string, mixed>
     */
    public static function read(string $path, string $sheet, array $remembered = [], array $chosen = []): array
    {
        $reader = IOFactory::createReader('Xlsx');
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly([$sheet]);
        $book = $reader->load($path);
        $ws = $book->getSheetByName($sheet);
        if (! $ws) {
            throw new \InvalidArgumentException('sheet');
        }
        $headingRow = self::headingRow($ws);
        if ($headingRow === null) {
            $book->disconnectWorksheets();

            return ['heading_row' => null, 'headings' => [], 'map' => [], 'pi' => [], 'jobs' => [], 'totals' => [], 'warnings' => ['no_heading']];
        }
        $lastCol = Coordinate::columnIndexFromString($ws->getHighestDataColumn($headingRow));
        $lastRow = $ws->getHighestDataRow();
        $at = fn (int $c, int $r) => self::value($ws->getCell([$c, $r]));

        // Headings, and each column's field.
        $headings = [];
        for ($c = 1; $c <= $lastCol; $c++) {
            $h = self::text($at($c, $headingRow));
            if ($h !== null) {
                $headings[Coordinate::stringFromColumnIndex($c)] = $h;
            }
        }
        $map = [];
        $unitPrice = null;
        foreach ($headings as $col => $h) {
            $field = $chosen[$col] ?? ($remembered[self::squash($h)] ?? self::guess($h));
            if ($field === 'unit_price') {
                $unitPrice ??= $col;

                continue;
            }
            if ($field === null || $field === self::IGNORE || ! in_array($field, self::FIELDS, true) || isset($map[$field])) {
                continue; // the first column of a field wins (a second "Order Qty" is the item's own)
            }
            $map[$field] = $col;
        }
        if (! isset($map['rate']) && $unitPrice !== null && ! isset($chosen[$unitPrice])) {
            $map['rate'] = $unitPrice;
        }
        $ci = fn (?string $col) => $col === null ? null : Coordinate::columnIndexFromString($col);

        // PI columns: headed, between Total Value (or the last item field) and Total Purchase.
        $pi = [];
        if (isset($map['total_purchase'])) {
            $from = $ci($map['total_value'] ?? null) ?? max(array_map($ci, array_values($map)));
            $to = $ci($map['total_purchase']);
            $used = array_flip(array_values($map));
            foreach ($headings as $col => $h) {
                $i = $ci($col);
                if ($i > $from && $i < $to && ! isset($used[$col]) && ($chosen[$col] ?? null) !== self::IGNORE && ! str_contains(self::squash($h), 'procurement')) {
                    $pi[$col] = $h;
                }
            }
        }
        $excessPct = null;
        if (isset($map['excess_qty']) && preg_match('/\+?\s*(\d+(?:\.\d+)?)\s*%/u', $headings[$map['excess_qty']], $m)) {
            $excessPct = (float) $m[1];
        }

        // The item: "Acessories Item" / "Trims Items" names it where the sheet has that column (its "Acc. Name"
        // is then a detail — a logo, a Tex), else "Acc. Name" does (Norban's sheets, 2026-12-06).
        $itemCol = $ci($map['category'] ?? $map['item'] ?? null);
        $detailCol = isset($map['category'], $map['item']) ? $ci($map['item']) : null;
        $firstItemCol = min(array_filter([$ci($map['category'] ?? null), $ci($map['item'] ?? null)]) ?: [1]);
        $jobs = [];
        $job = null;
        $totals = [];
        $warnings = [];
        $get = fn (string $field, int $r) => isset($map[$field]) ? $at($ci($map[$field]), $r) : null;
        for ($r = $headingRow + 1; $r <= $lastRow; $r++) {
            $item = $itemCol ? self::text($at($itemCol, $r)) : null;
            $detail = $detailCol ? self::text($at($detailCol, $r)) : null;
            if ($item === null && $detail !== null) {
                [$item, $detail] = [$detail, null];
            }
            // A total row: "Total Qty", "TOTAL", "Grand Total …" left of the items (or in the item column
            // itself), or a row of sums with no item, job or style (some sheets leave the label out).
            $label = '';
            for ($c = 1; $c < $firstItemCol; $c++) {
                $v = $at($c, $r);
                if (is_string($v) && trim($v) !== '') {
                    $label .= ' '.trim($v);
                }
            }
            if ($item !== null && preg_match('/^(grand\s+)?total\b/iu', $item)) {
                $label .= ' '.$item;
                $item = null;
            }
            $jobNo = self::text($get('job_no', $r));
            $style = self::text($get('style', $r));
            $sum = self::num($get('total_value', $r));
            $isTotal = $item === null && (preg_match('/\btotal\b/iu', $label) || ($jobNo === null && $style === null && $sum !== null && abs($sum) > 0));
            if ($isTotal) {
                $totals[] = ['row' => $r, 'label' => trim($label), 'grand' => (bool) preg_match('/grand/iu', $label),
                    'value' => $sum, 'purchase' => self::num($get('total_purchase', $r))];
                $job = null;

                continue;
            }
            // A job starts on the row with its number — or, its number left blank, its style.
            if (($jobNo !== null && ! preg_match('/\btotal\b/iu', $jobNo)) || $style !== null) {
                $jobs[] = [
                    'job_no' => $jobNo, 'style' => $style, 'order_qty' => self::num($get('order_qty', $r)),
                    'excess_qty' => self::num($get('excess_qty', $r)), 'fob_value' => self::num($get('fob_value', $r)), 'row' => $r, 'items' => [],
                ];
                $job = count($jobs) - 1;
            }
            if ($item === null) {
                continue;
            }
            if ($job === null) {
                // Items before any job number (a sheet without a Job column): one job for them all.
                $jobs[] = ['job_no' => null, 'style' => null, 'order_qty' => null, 'excess_qty' => null, 'fob_value' => null, 'row' => $r, 'items' => []];
                $job = count($jobs) - 1;
            }
            $usd = self::num($get('total_value', $r));
            $costDz = self::num($get('cost_dz', $r));
            $qty = $jobs[$job]['excess_qty'] ?? $jobs[$job]['order_qty'];
            $worked = false;
            // Worked out only when the sheet has no Total Value column: a Total Value left blank is the merchandiser's
            // own "not budgeted" (C&A 042's lot 20767), never filled in from Cost/Dz.
            if ($usd === null && ! isset($map['total_value']) && $costDz !== null && $qty) {
                $usd = $costDz * $qty / 12; // Total Value is Cost/Dz × Qty (with excess) ÷ 12 in every sheet seen
                $worked = true;
            }
            $issues = [];
            foreach ($pi as $col => $ref) {
                $v = self::num($at($ci($col), $r));
                if ($v !== null && abs($v) >= 0.005) {
                    $issues[] = ['ref' => $ref, 'usd' => round($v, 4)];
                }
            }
            $jobs[$job]['items'][] = [
                'row' => $r, 'item' => $item, 'detail' => $detail, 'supplier' => self::text($get('supplier', $r)),
                'nominated' => self::text($get('nominated', $r)), 'unit' => self::text($get('unit', $r)), 'consumption' => self::num($get('consumption', $r)), 'rate' => self::num($get('rate', $r)),
                'cost_pc' => self::num($get('cost_pc', $r)), 'cost_dz' => $costDz, 'acc_pct' => self::num($get('acc_pct', $r)), 'remarks' => self::text($get('remarks', $r)),
                'usd' => $usd === null ? null : round($usd, 4), 'worked_out' => $worked, 'issues' => $issues,
                'total_purchase' => self::num($get('total_purchase', $r)), 'diff' => self::num($get('diff', $r)),
            ];
        }
        $book->disconnectWorksheets();
        // One job however many blocks it has (a sheet may list a job twice, by part).
        $merged = [];
        foreach ($jobs as $j) {
            if ($j['items'] === []) {
                continue;
            }
            $key = $j['job_no'] === null ? 'row'.$j['row'] : mb_strtoupper($j['job_no']);
            if (isset($merged[$key])) {
                $merged[$key]['items'] = [...$merged[$key]['items'], ...$j['items']];
                foreach (['order_qty', 'excess_qty', 'fob_value'] as $f) {
                    $merged[$key][$f] = ($merged[$key][$f] ?? 0) + ($j[$f] ?? 0);
                }
            } else {
                $merged[$key] = $j;
            }
        }
        $jobs = array_values($merged);
        if (! isset($map['item']) && ! isset($map['category'])) {
            $warnings[] = 'no_item';
        }
        if (! isset($map['job_no'])) {
            $warnings[] = 'no_job';
        }
        if (! isset($map['total_value']) && ! isset($map['cost_dz'])) {
            $warnings[] = 'no_value';
        }

        // The sheet's own grand total: a "Grand Total" row, else the last total row when it adds up the others.
        $grand = collect($totals)->filter(fn ($t) => $t['grand'] && $t['value'] !== null)->last();
        if (! $grand && count($totals) > 1) {
            $last = end($totals);
            $sumOthers = array_sum(array_map(fn ($t) => (float) $t['value'], array_slice($totals, 0, -1)));
            if ($last['value'] !== null && abs($last['value'] - $sumOthers) < max(0.05, abs($sumOthers) * 0.0001)) {
                $grand = $last;
            }
        }
        if (! $grand && count($totals) === 1) {
            $grand = $totals[0];
        }

        return [
            'heading_row' => $headingRow, 'headings' => $headings, 'map' => $map, 'pi' => $pi, 'excess_pct' => $excessPct,
            'jobs' => $jobs, 'totals' => ['file_value' => $grand['value'] ?? null, 'file_purchase' => $grand['purchase'] ?? null, 'row' => $grand['row'] ?? null],
            'warnings' => $warnings,
        ];
    }
}
