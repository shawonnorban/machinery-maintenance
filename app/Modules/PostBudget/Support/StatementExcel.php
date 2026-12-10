<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Support;

use App\Shared\Formula\Formula;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Post-Budget → Statement → Excel, laid out as Norban's "STATEMENT OF BUDGET
 * SHEET": the title and company on top, then two heading rows — each
 * group's name across its columns (as the book's COST / % OF COST), the
 * column names under it — one row per budget, and the totals row. Amounts
 * in $, percentages with two places, MATCHED and the balances red when the
 * sheet's colour rules say so.
 */
final class StatementExcel
{
    private const MONEY = '[$$-409]#,##0.00;[Red]-[$$-409]#,##0.00';

    private const TONES = ['green' => 'C6EFCE', 'yellow' => 'FFEB9C', 'lightred' => 'FFC7CE', 'red' => 'FF0000', 'blue' => 'DCEAF7', 'peach' => 'F6C6AD', 'cyan' => 'CCF2FF', 'gray' => 'E5E7EB', 'orange' => 'FDE2C4', 'pink' => 'FFDCFF', 'purple' => 'E9D5FF', 'highlight' => 'FFFF00', 'brightgreen' => '00B050'];

    /**
     * @param  Collection<int, \App\Modules\PostBudget\Models\PsbColumn>  $columns
     * @param  Collection<int, \App\Modules\PostBudget\Models\PsbGroup>  $groups
     * @param  list<array<string, mixed>>  $rows  each budget as StatementSheet::read() gives it
     * @param  array<string, float|null>  $totals
     */
    public static function book(Collection $columns, Collection $groups, array $rows, array $totals, string $company = ''): Spreadsheet
    {
        $book = new Spreadsheet;
        $ws = $book->getActiveSheet();
        $ws->setTitle('Statement');
        $n = max(1, $columns->count());
        $last = Coordinate::stringFromColumnIndex($n);
        $ws->setCellValue('A1', 'STATEMENT OF BUDGET SHEET');
        $ws->mergeCells("A1:{$last}1");
        $ws->setCellValue('A2', mb_strtoupper((string) $company).'  ·  '.now(StatementSheet::TIMEZONE)->format('d-M-Y'));
        $ws->mergeCells("A2:{$last}2");
        $ws->getStyle("A1:{$last}2")->applyFromArray(['font' => ['bold' => true, 'size' => 14], 'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER]]);

        // Row 4: the groups across their columns; row 5: the column names.
        $groupName = $groups->pluck('name', 'id');
        $groupTone = $groups->pluck('tone', 'id');
        $i = 0;
        $cols = $columns->values();
        while ($i < $cols->count()) {
            $j = $i;
            while ($j + 1 < $cols->count() && $cols[$j + 1]->group_id === $cols[$i]->group_id) {
                $j++;
            }
            $from = Coordinate::stringFromColumnIndex($i + 1);
            $to = Coordinate::stringFromColumnIndex($j + 1);
            $ws->setCellValue("{$from}4", mb_strtoupper(preg_replace('/^\d+\.\s*/', '', (string) ($groupName[$cols[$i]->group_id] ?? ''))));
            if ($from !== $to) {
                $ws->mergeCells("{$from}4:{$to}4");
            }
            $tone = self::TONES[$groupTone[$cols[$i]->group_id] ?? ''] ?? 'E5E7EB';
            $ws->getStyle("{$from}4:{$to}5")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($tone);
            $i = $j + 1;
        }
        foreach ($cols as $k => $c) {
            $col = Coordinate::stringFromColumnIndex($k + 1);
            $ws->setCellValue("{$col}5", mb_strtoupper($c->label));
            $ws->getColumnDimension($col)->setWidth(max(8, min(40, $c->width / 7)));
        }

        $first = 6;
        foreach ($rows as $r => $values) {
            $line = $first + $r;
            foreach ($cols as $k => $c) {
                $v = $values[$c->key] ?? null;
                if (Formula::blank($v)) {
                    continue;
                }
                $cell = Coordinate::stringFromColumnIndex($k + 1).$line;
                if ($c->type === 'date' && Formula::day($v) !== null) {
                    $ws->setCellValue($cell, Date::PHPToExcel(Carbon::parse(substr((string) $v, 0, 10))));
                } elseif (in_array($c->type, ['number', 'money', 'percent', 'days'], true) && is_numeric($v)) {
                    $ws->setCellValue($cell, (float) $v);
                } else {
                    $ws->setCellValueExplicit($cell, is_array($v) ? implode(', ', $v) : (string) $v, DataType::TYPE_STRING);
                }
                if ($tone = self::ruleTone($c->color_rules ?? [], $v)) {
                    $ws->getStyle($cell)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::TONES[$tone] ?? 'FFFFFF');
                }
            }
        }
        $end = $first + count($rows);
        // The totals row.
        $ws->setCellValue("A{$end}", 'TOTAL');
        foreach ($cols as $k => $c) {
            if (array_key_exists($c->key, $totals) && $totals[$c->key] !== null) {
                $ws->setCellValue(Coordinate::stringFromColumnIndex($k + 1).$end, (float) $totals[$c->key]);
            }
        }
        foreach ($cols as $k => $c) {
            $col = Coordinate::stringFromColumnIndex($k + 1);
            $format = match ($c->type) {
                'money' => self::MONEY,
                'date' => 'd-mmm-yy',
                'percent' => '0.00"%"',
                'number' => $c->decimals ? '#,##0.'.str_repeat('0', (int) $c->decimals) : '#,##0',
                default => null,
            };
            if ($format) {
                $ws->getStyle("{$col}{$first}:{$col}{$end}")->getNumberFormat()->setFormatCode($format);
            }
        }
        $ws->getStyle("A4:{$last}5")->applyFromArray(['font' => ['bold' => true, 'size' => 10], 'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true]]);
        $ws->getRowDimension(5)->setRowHeight(32);
        $ws->getStyle("A{$end}:{$last}{$end}")->applyFromArray(['font' => ['bold' => true], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF2F7']]]);
        $ws->getStyle("A4:{$last}{$end}")->applyFromArray([
            'font' => ['name' => 'Calibri'],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '9CA3AF']]],
        ]);
        $ws->freezePane('D6');

        return $book;
    }

    /** The first colour rule a value meets (as the sheet's). */
    private static function ruleTone(array $rules, mixed $v): ?string
    {
        $n = is_numeric($v) ? (float) $v : null;
        foreach ($rules as $r) {
            $a = $r['value'] ?? null;
            $b = $r['value2'] ?? null;
            $hit = match ($r['op'] ?? '') {
                'any' => true,
                'eq' => (string) $v === (string) $a,
                'neq' => (string) $v !== (string) $a,
                'contains' => $a !== null && str_contains(mb_strtolower((string) $v), mb_strtolower((string) $a)),
                'lt' => $n !== null && is_numeric($a) && $n < (float) $a,
                'lte' => $n !== null && is_numeric($a) && $n <= (float) $a,
                'gt' => $n !== null && is_numeric($a) && $n > (float) $a,
                'gte' => $n !== null && is_numeric($a) && $n >= (float) $a,
                'between' => $n !== null && is_numeric($a) && is_numeric($b) && $n >= (float) $a && $n <= (float) $b,
                default => false,
            };
            if ($hit) {
                return $r['tone'] ?? null;
            }
        }

        return null;
    }
}
