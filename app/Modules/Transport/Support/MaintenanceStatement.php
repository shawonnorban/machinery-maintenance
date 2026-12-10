<?php

declare(strict_types=1);

namespace App\Modules\Transport\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * A vehicle's maintenance statement, as Transport keeps it today in
 * Vehicle_Maitanance_Information.xlsx (user, 2026-12-03): one sheet per
 * vehicle — "Summary Of Vehicle Maintenance", "Car No : DM-DA-11-9103" —
 * the bills grouped under "Month Of : May-2026" (newest month first), each
 * bill's number, date and workshop beside all its lines (item, qty, unit,
 * amount), a Sub Total under every month and the vehicle's Grand Total.
 *
 * `for()` gives the page its data; `book()` writes the same thing as that
 * workbook, a sheet per vehicle named by the last four digits of its number.
 */
final class MaintenanceStatement
{
    /**
     * The statement of each vehicle the query's bills belong to.
     *
     * @return list<array<string, mixed>>
     */
    public static function for(Builder $bills): array
    {
        $rows = $bills->orderBy('b.bill_date')->orderBy('b.bill_no')
            ->leftJoin('tms_bill_postings as p', 'p.id', '=', 'b.posting_id')
            ->get(['b.id', 'b.bill_no', 'b.bill_date', 'b.month_of', 'b.workshop_name', 'b.total_amount', 'b.vehicle_id', 'v.reg_no', 'v.name as vehicle',
                'b.posting_status', 'b.posted_on', 'p.posting_no']);
        $lines = DB::table('tms_maintenance_bill_lines')->whereIn('bill_id', $rows->pluck('id'))->orderBy('line_no')
            ->get(['bill_id', 'item_name', 'quantity', 'unit', 'amount'])->groupBy('bill_id');

        $out = [];
        foreach ($rows->groupBy('vehicle_id') as $vehicleBills) {
            $first = $vehicleBills->first();
            $months = [];
            foreach ($vehicleBills as $b) {
                [$key, $label] = self::month($b->month_of, $b->bill_date);
                $months[$key] ??= ['key' => $key, 'label' => $label, 'bills' => [], 'subtotal' => 0.0];
                $items = ($lines[$b->id] ?? collect())->map(fn ($l): array => [
                    'item' => $l->item_name, 'qty' => $l->quantity === null ? null : (float) $l->quantity, 'unit' => $l->unit, 'amount' => (float) $l->amount,
                ])->values()->all();
                // A bill brought over without lines still shows, as one line of its total.
                if ($items === []) {
                    $items = [['item' => '—', 'qty' => null, 'unit' => null, 'amount' => (float) $b->total_amount]];
                }
                $amount = array_sum(array_column($items, 'amount'));
                $months[$key]['bills'][] = ['id' => $b->id, 'bill_no' => (string) $b->bill_no, 'bill_date' => $b->bill_date ? substr((string) $b->bill_date, 0, 10) : null,
                    'workshop' => trim((string) $b->workshop_name), 'amount' => round($amount, 2), 'lines' => $items,
                    // Its posting with Accounts (2026-12-03).
                    'posting' => ['status' => $b->posting_status ?? 'NONE', 'posted_on' => $b->posted_on ? substr((string) $b->posted_on, 0, 10) : null, 'posting_no' => $b->posting_no]];
                $months[$key]['subtotal'] = round($months[$key]['subtotal'] + $amount, 2);
            }
            krsort($months);
            $months = array_values($months);
            $posting = ['posted' => 0.0, 'none' => 0.0];
            foreach ($months as $m) {
                foreach ($m['bills'] as $bill) {
                    $posting[$bill['posting']['status'] === 'POSTED' ? 'posted' : 'none'] += $bill['amount'];
                }
            }
            $out[] = [
                'reg_no' => $first->reg_no, 'vehicle' => $first->vehicle,
                'posting' => array_map(fn ($v) => round($v, 2), $posting),
                'bills' => $vehicleBills->count(), 'total' => round(array_sum(array_column($months, 'subtotal')), 2),
                'workshops' => $vehicleBills->map(fn ($b) => mb_strtolower(trim((string) $b->workshop_name)))->filter()->unique()->count(),
                'last_date' => $vehicleBills->max('bill_date') ? substr((string) $vehicleBills->max('bill_date'), 0, 10) : null,
                'months' => $months,
            ];
        }
        usort($out, fn (array $a, array $b) => strcmp((string) $a['reg_no'], (string) $b['reg_no']));

        return $out;
    }

    /**
     * The workbook: a sheet per vehicle, laid out as Transport's own.
     *
     * @param  list<array<string, mixed>>  $statements
     */
    public static function book(array $statements, string $company): Spreadsheet
    {
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('Annotech ERP')->setTitle('Vehicle Maintenance Information');
        $book->removeSheetByIndex(0);
        $used = [];
        foreach ($statements as $s) {
            $name = self::sheetName((string) $s['reg_no'], $used);
            $sheet = $book->createSheet()->setTitle($name);
            self::write($sheet, $s, $company);
        }
        if ($book->getSheetCount() === 0) {
            $book->createSheet()->setTitle('Maintenance')->setCellValue('A1', 'No bill matches.');
        }
        $book->setActiveSheetIndex(0);

        return $book;
    }

    /** @param array<string, mixed> $s */
    private static function write(Worksheet $sheet, array $s, string $company): void
    {
        $thin = ['borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '9CA3AF']]]];
        $band = fn (string $rgb) => ['fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $rgb]]];
        foreach (['A' => 20, 'B' => 13, 'C' => 30, 'D' => 46, 'E' => 8, 'F' => 8, 'G' => 14, 'H' => 30] as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }

        $sheet->mergeCells('A1:H1')->setCellValue('A1', 'Summary Of Vehicle Maintenance');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->mergeCells('A2:H2')->setCellValue('A2', 'Car No : '.$s['reg_no'].($s['vehicle'] ? '  ('.$s['vehicle'].')' : '').'   ·   '.$company);
        $sheet->getStyle('A2')->getFont()->setBold(true)->setSize(12);
        $sheet->getStyle('A1:A2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->fromArray(['Bill / Invoice No', 'Bill Date', 'Workshop Name', 'Type Of Maintenance', 'Qty', 'Unit', 'Amount', 'Posting'], null, 'A3');
        $sheet->getStyle('A3:H3')->applyFromArray($thin + $band('4F46E5'));
        $sheet->getStyle('A3:H3')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');

        $r = 4;
        $subtotals = [];
        foreach ($s['months'] as $month) {
            $sheet->mergeCells("A{$r}:H{$r}")->setCellValue("A{$r}", 'Month Of : '.$month['label']);
            $sheet->getStyle("A{$r}:H{$r}")->applyFromArray($thin + $band('E0E7FF'));
            $sheet->getStyle("A{$r}")->getFont()->setBold(true);
            $r++;
            $start = $r;
            foreach ($month['bills'] as $bill) {
                $top = $r;
                foreach ($bill['lines'] as $line) {
                    $sheet->setCellValue("D{$r}", $line['item']);
                    if ($line['qty'] !== null) {
                        $sheet->setCellValue("E{$r}", $line['qty']);
                    }
                    $sheet->setCellValue("F{$r}", $line['unit'] ?? '');
                    $sheet->setCellValue("G{$r}", $line['amount']);
                    $r++;
                }
                $bottom = $r - 1;
                $sheet->setCellValueExplicit("A{$top}", $bill['bill_no'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                if ($bill['bill_date']) {
                    $sheet->setCellValue("B{$top}", \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(CarbonImmutable::parse($bill['bill_date'])->startOfDay()));
                    $sheet->getStyle("B{$top}")->getNumberFormat()->setFormatCode('dd-mmm-yy');
                }
                $sheet->setCellValue("C{$top}", $bill['workshop']);
                $sheet->setCellValue("H{$top}", self::postingText($bill['posting']));
                if ($bottom > $top) {
                    foreach (['A', 'B', 'C', 'H'] as $col) {
                        $sheet->mergeCells("{$col}{$top}:{$col}{$bottom}");
                    }
                }
                $sheet->getStyle("H{$top}:H{$bottom}")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
                $sheet->getStyle("A{$top}:C{$bottom}")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setHorizontal(Alignment::HORIZONTAL_CENTER)->setWrapText(true);
            }
            $sheet->getStyle("A{$start}:H".($r - 1))->applyFromArray($thin);
            $sheet->mergeCells("A{$r}:F{$r}")->setCellValue("A{$r}", 'Sub Total');
            $sheet->setCellValue("G{$r}", '=SUM(G'.$start.':G'.($r - 1).')');
            $sheet->getStyle("A{$r}:H{$r}")->applyFromArray($thin + $band('F3F4F6'));
            $sheet->getStyle("A{$r}:H{$r}")->getFont()->setBold(true);
            $sheet->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $subtotals[] = "G{$r}";
            $r++;
        }
        $sheet->mergeCells("A{$r}:F{$r}")->setCellValue("A{$r}", 'Grand Total');
        $sheet->setCellValue("G{$r}", $subtotals ? '='.implode('+', $subtotals) : 0);
        $sheet->getStyle("A{$r}:H{$r}")->applyFromArray($thin + $band('C7D2FE'));
        $sheet->getStyle("A{$r}:H{$r}")->getFont()->setBold(true);
        $sheet->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        $sheet->getStyle("G4:G{$r}")->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle("E4:E{$r}")->getNumberFormat()->setFormatCode('#,##0.###');
        $sheet->getStyle("D4:D{$r}")->getAlignment()->setWrapText(true);
        $sheet->freezePane('A4');
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(3, 3);
    }

    /** @param array<string, mixed> $p */
    private static function postingText(array $p): string
    {
        $d = fn (?string $iso) => $iso ? CarbonImmutable::parse($iso)->format('d-M-y') : '';

        return $p['status'] === 'POSTED' ? trim('Posted '.$d($p['posted_on']).($p['posting_no'] ? ' · '.$p['posting_no'] : '')) : 'Not posted';
    }

    /**
     * "May-2026" as the bill was kept (its Month Of), else the bill date's month.
     *
     * @return array{0: string, 1: string} sortable key, label
     */
    private static function month(?string $monthOf, ?string $date): array
    {
        $text = trim((string) $monthOf);
        if ($text !== '') {
            foreach (['F-Y', 'M-Y', 'F Y', 'M Y', 'F-y', 'M-y'] as $format) {
                try {
                    $at = CarbonImmutable::createFromFormat("!{$format}", $text);
                    if ($at !== false && $at->year > 2000) {
                        return [$at->format('Y-m'), $at->format('F-Y')];
                    }
                } catch (\Throwable) {
                    // Try the next way it may be written.
                }
            }
        }
        if ($date) {
            $at = CarbonImmutable::parse($date);

            return [$at->format('Y-m'), $at->format('F-Y')];
        }

        return ['0000-00', '—'];
    }

    /**
     * The last four digits of the number ("DM-DA-11-9103" → "9103"), as Transport names its sheets; kept unique.
     *
     * @param  array<string, true>  $used
     */
    private static function sheetName(string $reg, array &$used): string
    {
        $base = preg_match('/(\d{4})\s*$/', $reg, $m) ? $m[1] : mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', '', $reg) ?: 'Vehicle', 0, 28);
        $name = $base;
        for ($i = 2; isset($used[mb_strtolower($name)]); $i++) {
            $name = mb_substr($base, 0, 26).'-'.$i;
        }
        $used[mb_strtolower($name)] = true;

        return $name;
    }
}
