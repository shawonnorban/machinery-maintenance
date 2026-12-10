<?php

declare(strict_types=1);

namespace App\Modules\PreBudget\Support;

use App\Modules\PreBudget\Models\PbBom;
use App\Modules\PreBudget\Models\PbBudget;
use App\Modules\PreBudget\Models\PbColumn;
use App\Shared\Formula\Formula;
use App\Shared\Files\Models\FileAttachment;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The Accessories Budget as an Excel book (user, 2026-12-07), laid out as
 * Print BOM has it: the title and the budget's head, the totals strip, then
 * the worksheet — the company's shown columns (Acc Budget Column Setup) under
 * their groups, each style's cells (SL … Style Value, the artwork in its
 * cell) spanning its accessory rows and its yellow TOTAL row. One BOM, or
 * every BOM of the budget. Numbers stay numbers, so the book can be added up.
 */
final class AccessoryBook
{
    private const STYLE_FILL = 'D9D9D9';

    private const LINE_FILL = 'BDD7EE';

    private const TOTAL_FILL = 'FFF2CC';

    private const LINE_HEIGHT = 22;

    /**
     * @param  list<array<string, mixed>>  $boms  BomSheet::bom() of each BOM to put in
     */
    public static function book(PbBudget $b, array $boms, BomColumns $cols): Spreadsheet
    {
        $book = new Spreadsheet;
        $ws = $book->getActiveSheet();
        $ws->setTitle('Accessories Budget');

        $shown = $cols->columns->filter(fn (PbColumn $c) => ! $c->hidden && $cols->access($c) !== 'none')->values();
        $styleCols = $shown->filter(fn (PbColumn $c) => $cols->isStyle($c))->values()->all();
        $lineCols = $shown->reject(fn (PbColumn $c) => $cols->isStyle($c))->values()->all();
        $all = array_merge($styleCols, $lineCols);
        $last = max(count($all), 4);
        $lastL = Coordinate::stringFromColumnIndex($last);
        $styles = array_merge(...array_map(fn ($m) => $m['styles'], $boms ?: [['styles' => []]]));

        // The title and the budget's head.
        $title = count($boms) === 1 ? "Accessories Budget — {$boms[0]['bom_no']}" : "Accessories Budget — {$b->label()}";
        $ws->setCellValue('A1', $title);
        $ws->mergeCells("A1:{$lastL}1");
        $ws->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $head = array_filter([
            'Pre-Budget No: '.$b->label(),
            'Buyer: '.($b->buyer_name ?: '—'),
            $b->contract_no ? 'Contract No: '.$b->contract_no : null,
            'BOM: '.(implode(', ', array_map(fn ($m) => $m['bom_no'].' ('.($m['status'] === PbBom::FINAL ? 'Final' : 'Draft').')', $boms)) ?: '—'),
        ]);
        $ws->setCellValue('A2', implode('   ·   ', $head));
        $ws->mergeCells("A2:{$lastL}2");
        $ws->getStyle('A2')->getFont()->getColor()->setRGB('475569');

        // The totals strip: four blocks across the sheet, label over value.
        $qty = array_sum(array_map(fn ($s) => (float) ($s['order_qty'] ?? 0), $styles));
        $orderValue = array_sum(array_map(fn ($s) => (float) ($s['style_value'] ?? 0), $styles));
        $cost = array_sum(array_map(fn ($s) => (float) ($s['value'] ?? 0), $styles));
        $strip = [
            ['Total Order Qty', $qty, '#,##0 "Pcs"'],
            ['Total Order Value', $orderValue, '"$"#,##0.00'],
            ['Total Accessories Cost', $cost, '"$"#,##0.00'],
            ['Avg Cost Per Pcs', $qty > 0 ? round($cost / $qty, 4) : 0, '"$"#,##0.0000'],
        ];
        $per = intdiv($last, 4);
        foreach ($strip as $i => [$label, $value, $format]) {
            $from = Coordinate::stringFromColumnIndex($i * $per + 1);
            $to = Coordinate::stringFromColumnIndex($i === 3 ? $last : ($i + 1) * $per);
            $ws->setCellValue("{$from}4", $label);
            $ws->setCellValue("{$from}5", $value);
            $ws->mergeCells("{$from}4:{$to}4");
            $ws->mergeCells("{$from}5:{$to}5");
            $ws->getStyle("{$from}5")->getNumberFormat()->setFormatCode($format);
        }
        $ws->getStyle("A4:{$lastL}4")->applyFromArray(['font' => ['size' => 9, 'color' => ['rgb' => '64748B']]]);
        $ws->getStyle("A5:{$lastL}5")->applyFromArray(['font' => ['bold' => true, 'size' => 12]]);
        $ws->getStyle("A4:{$lastL}5")->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            'borders' => ['outline' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']]],
        ]);

        // The group row over the column labels.
        $groupRow = 7;
        $labelRow = 8;
        $names = $cols->groups->pluck('name', 'id')->all();
        $runStart = 1;
        foreach ($all as $i => $c) {
            $col = $i + 1;
            $next = $all[$i + 1] ?? null;
            if ($next === null || $next->group_id !== $c->group_id) {
                $from = Coordinate::stringFromColumnIndex($runStart);
                $to = Coordinate::stringFromColumnIndex($col);
                $ws->setCellValue("{$from}{$groupRow}", mb_strtoupper((string) ($names[$c->group_id] ?? '')));
                if ($from !== $to) {
                    $ws->mergeCells("{$from}{$groupRow}:{$to}{$groupRow}");
                }
                $ws->getStyle("{$from}{$groupRow}:{$to}{$groupRow}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($cols->isStyle($c) ? self::STYLE_FILL : self::LINE_FILL);
                $runStart = $col + 1;
            }
            $letter = Coordinate::stringFromColumnIndex($col);
            $ws->setCellValue("{$letter}{$labelRow}", mb_strtoupper((string) $c->label));
            $ws->getColumnDimension($letter)->setWidth(max(4, round(max((int) ($c->width ?: 130), 24) / 7, 1)));
            if ($c->vertical) {
                $ws->getStyle("{$letter}{$labelRow}")->getAlignment()->setTextRotation(90);
            }
        }
        if ($all !== []) {
            $ws->getStyle("A{$groupRow}:{$lastL}{$groupRow}")->getFont()->setBold(true)->setSize(9);
            $ws->getStyle("A{$labelRow}:{$lastL}{$labelRow}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 9], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F2F2F2']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            ]);
            $ws->getRowDimension($labelRow)->setRowHeight(48);
        }

        // Each style: its cells spanning its rows, one row per accessory, then its TOTAL row.
        $r = $labelRow;
        $nStyle = count($styleCols);
        $nLine = count($lineCols);
        $firstKpi = null;
        foreach ($lineCols as $i => $c) {
            if ($c->kpi === 'SUM' || $c->kpi === 'AVG') {
                $firstKpi = $i;
                break;
            }
        }
        $files = self::artwork($styles);
        $tmp = [];
        foreach ($styles as $si => $s) {
            $lines = $s['lines'] ?: [null];
            $top = $r + 1;
            foreach ($lines as $line) {
                $r++;
                $ws->getRowDimension($r)->setRowHeight(self::LINE_HEIGHT);
                if ($line === null) {
                    if ($nLine > 0) {
                        $from = Coordinate::stringFromColumnIndex($nStyle + 1);
                        $ws->setCellValue("{$from}{$r}", 'No accessories added');
                        $ws->mergeCells("{$from}{$r}:{$lastL}{$r}");
                        $ws->getStyle("{$from}{$r}")->getFont()->setItalic(true)->getColor()->setRGB('94A3B8');
                        $ws->getStyle("{$from}{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    }

                    continue;
                }
                foreach ($lineCols as $i => $c) {
                    self::put($ws, $nStyle + $i + 1, $r, $c, $c->key === 'item_order_qty' && Formula::num($line[$c->key] ?? null) === null ? ($s['order_qty'] ?? null) : ($line[$c->key] ?? null));
                }
            }
            // The TOTAL row.
            $r++;
            $ws->getRowDimension($r)->setRowHeight(self::LINE_HEIGHT);
            if ($nLine > 0) {
                $upto = $firstKpi ?? $nLine;
                if ($upto > 0) {
                    $from = Coordinate::stringFromColumnIndex($nStyle + 1);
                    $to = Coordinate::stringFromColumnIndex($nStyle + $upto);
                    $ws->setCellValue("{$from}{$r}", 'TOTAL');
                    if ($from !== $to) {
                        $ws->mergeCells("{$from}{$r}:{$to}{$r}");
                    }
                    $ws->getStyle("{$from}{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                }
                foreach (array_slice($lineCols, $upto, null, true) as $i => $c) {
                    if ($c->kpi === 'SUM' || $c->kpi === 'AVG') {
                        self::put($ws, $nStyle + $i + 1, $r, $c, $s['totals'][$c->key] ?? null);
                    }
                }
                $ws->getStyle(Coordinate::stringFromColumnIndex($nStyle + 1)."{$r}:{$lastL}{$r}")->applyFromArray([
                    'font' => ['bold' => true], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::TOTAL_FILL]],
                ]);
            }
            // The style's own cells, each one cell down its rows.
            foreach ($styleCols as $i => $c) {
                $letter = Coordinate::stringFromColumnIndex($i + 1);
                if ($r > $top) {
                    $ws->mergeCells("{$letter}{$top}:{$letter}{$r}");
                }
                $style = $ws->getStyle("{$letter}{$top}");
                $style->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
                if ($c->vertical && $c->key !== 'sl') {
                    $style->getAlignment()->setTextRotation(90);
                }
                match ($c->key) {
                    'sl' => $ws->setCellValue("{$letter}{$top}", $si + 1),
                    'artwork' => ($file = $files[$s['cells']['artwork'] ?? ''] ?? null) ? BudgetOverview::picture($ws, $file, $i + 1, $top, $tmp, $r - $top + 1) : null,
                    'order_qty' => self::number($ws, "{$letter}{$top}", $s['cells']['order_qty'] ?? null, '#,##0 "Pcs"'),
                    'fob' => self::number($ws, "{$letter}{$top}", $s['cells']['fob'] ?? null, '0.00##'),
                    'style_value' => self::number($ws, "{$letter}{$top}", $s['cells']['style_value'] ?? null, '"$"#,##0.00'),
                    default => self::put($ws, $i + 1, $top, $c, $s['cells'][$c->key] ?? null),
                };
                if (in_array($c->key, ['sl', 'style', 'job_no'], true)) {
                    $style->getFont()->setBold(true);
                }
            }
        }

        if ($all !== []) {
            $ws->getStyle("A{$groupRow}:{$lastL}{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('BFBFBF');
            if ($r > $labelRow) {
                $ws->getStyle(Coordinate::stringFromColumnIndex($nStyle + 1).($labelRow + 1).":{$lastL}{$r}")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
            }
            $ws->freezePane(Coordinate::stringFromColumnIndex($nStyle + 1).($labelRow + 1));
            $ws->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($groupRow, $labelRow);
        }
        if ($styles === []) {
            $ws->setCellValue('A'.($labelRow + 1), 'No Accessories Budget has been created for this budget yet.');
        }
        $ws->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToWidth(1)->setFitToHeight(0);
        $ws->setSelectedCell('A1');

        return $book;
    }

    /** A line's value in its column: a number with the column's format, else its text. */
    private static function put(Worksheet $ws, int $col, int $row, PbColumn $c, mixed $v): void
    {
        $at = Coordinate::stringFromColumnIndex($col).$row;
        if ($v === null || $v === '' || $v === []) {
            return;
        }
        if (is_array($v)) {
            $ws->setCellValueExplicit($at, implode(', ', array_map(fn ($x) => (string) $x, $v)), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);

            return;
        }
        $n = is_bool($v) ? null : Formula::num($v);
        $format = self::format($c);
        if ($n !== null && $format !== null) {
            self::number($ws, $at, $n, $format);
            $ws->getStyle($at)->getAlignment()->setHorizontal(in_array($c->key, ['extra_percent', 'acc_pct', 'item_order_qty', 'qty_with'], true) ? Alignment::HORIZONTAL_CENTER : Alignment::HORIZONTAL_RIGHT);
            if ($c->key === BomCatalog::VALUE) {
                $ws->getStyle($at)->getFont()->setBold(true);
            }

            return;
        }
        // A code, a supplier, a unit: text as typed (an item code like 0012 keeps its zeros).
        $ws->setCellValueExplicit($at, Formula::text($v), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
    }

    private static function number(Worksheet $ws, string $at, mixed $v, string $format): void
    {
        $n = Formula::num($v);
        if ($n === null) {
            return;
        }
        $ws->setCellValue($at, $n);
        $ws->getStyle($at)->getNumberFormat()->setFormatCode($format);
    }

    /** The Excel number format of a column, as Print BOM shows it; null = not a number column. */
    private static function format(PbColumn $c): ?string
    {
        return match ($c->key) {
            'item_order_qty', 'qty_with' => '#,##0',
            'extra_percent', 'acc_pct' => '0.00"%"',
            'cost_pc', 'cost_dz' => '#,##0.00####',
            'rate' => '#,##0.00######',
            BomCatalog::VALUE => '#,##0.00',
            'body_cons', 'item_cons' => '0.####',
            default => match ($c->type) {
                'percent' => '0.00"%"',
                'days' => '#,##0',
                'money' => '"'.($c->prefix ?: '$').'"#,##0.'.str_repeat('0', max((int) ($c->decimals ?? 2), 0)),
                'number', 'currency', 'system' => $c->type === 'system' && $c->decimals === null ? null : '#,##0'.((int) ($c->decimals ?? 2) > 0 ? '.'.str_repeat('0', min((int) ($c->decimals ?? 2), 2)).str_repeat('#', max((int) ($c->decimals ?? 2) - 2, 0)) : ''),
                default => null,
            },
        };
    }

    /**
     * The styles' artwork files, by the artwork link a style's cells hold (/api/files/{id}/download).
     *
     * @param  list<array<string, mixed>>  $styles
     * @return array<string, FileAttachment>
     */
    private static function artwork(array $styles): array
    {
        $byLink = [];
        foreach ($styles as $s) {
            $link = (string) ($s['cells']['artwork'] ?? '');
            if (preg_match('#/files/([0-9A-Za-z]{26})/#', $link, $m)) {
                $byLink[$link] = $m[1];
            }
        }
        if ($byLink === []) {
            return [];
        }
        $files = FileAttachment::query()->whereIn('id', array_values(array_unique($byLink)))->where('mime_type', 'like', 'image/%')->get()->keyBy('id');

        return array_filter(array_map(fn ($id) => $files->get($id), $byLink));
    }
}
