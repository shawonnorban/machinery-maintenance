<?php

declare(strict_types=1);

namespace App\Modules\QualityTally\Http\Controllers\Api;

use App\Modules\QualityTally\Http\Controllers\Concerns\GuardsSections;
use App\Modules\QualityTally\Models\QtJob;
use App\Modules\QualityTally\Support\QtBook;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use App\Shared\Support\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The hourly defect report of one line on one day (user, 2026-11-28, the
 * app's Reports: cutting, sewing and quality for now): every defect of the
 * section down the side, Hour 1 – Hour 10 across (Hour 1 being the hour the
 * first piece was checked), the totals, checked, pass, defective garments,
 * defect, rectify and reject quantities, DHU and efficiency under them, and a
 * line for the signature — viewed in the app and exported to Excel in the
 * factory's own layout, its column headers and widths fixed.
 */
class QtHourlyReportApiController extends ApiController
{
    use GuardsSections;

    private const HOURS = 10;

    public function show(Request $request, QtReportApiController $sheets): JsonResponse
    {
        return ApiResponse::ok($this->report($request, $sheets));
    }

    public function excel(Request $request, QtReportApiController $sheets): StreamedResponse
    {
        $r = $this->report($request, $sheets);
        $book = new Spreadsheet;
        $ws = $book->getActiveSheet();
        $ws->setTitle(mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', ' ', $r['line'] ?? 'Report'), 0, 31));
        $last = 'M';
        $thin = ['borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '808080']]]];
        $shade = ['fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E7E6E6']]];

        // Fixed widths (user: the column headers and their sizes stay as the sample).
        $ws->getColumnDimension('A')->setWidth(22);
        $ws->getColumnDimension('B')->setWidth(8);
        foreach (range('C', 'L') as $col) {
            $ws->getColumnDimension($col)->setWidth(9.5);
        }
        $ws->getColumnDimension('M')->setWidth(10);

        $ws->setCellValue('A1', $r['title']);
        $ws->mergeCells("A1:{$last}1");
        $ws->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $ws->setCellValue('A2', __('qtally.hr.date').': '.$r['date_label']);
        $ws->mergeCells("A2:{$last}2");
        $ws->setCellValue('A3', $r['info']);
        $ws->mergeCells("A3:{$last}3");
        $ws->setCellValue('A4', $r['started_line']);
        $ws->mergeCells("A4:{$last}4");
        foreach ([2, 3, 4] as $row) {
            $ws->getStyle("A{$row}")->getFont()->setSize(10);
        }

        $row = 5;
        $head = [__('qtally.hr.defect_name'), __('qtally.hr.code')];
        for ($i = 1; $i <= self::HOURS; $i++) {
            $head[] = __('qtally.hr.hour_n', ['n' => $i]);
        }
        $head[] = __('qtally.hr.total');
        $ws->fromArray($head, null, "A{$row}");
        $ws->getStyle("A{$row}:{$last}{$row}")->getFont()->setBold(true);
        $ws->getStyle("A{$row}:{$last}{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $top = $row;

        foreach ($r['defects'] as $d) {
            $row++;
            $ws->fromArray([$d['name'], $d['code'], ...$d['hours'], $d['total']], null, "A{$row}", true);
        }
        foreach ($r['summary'] as $s) {
            $row++;
            $values = array_map(fn ($v) => $v === null ? '' : $v, [...$s['hours'], $s['total']]);
            $ws->fromArray([$s['label'], '', ...$values], null, "A{$row}", true);
            $ws->getStyle("A{$row}:B{$row}")->applyFromArray($shade);
            $ws->getStyle("A{$row}:{$last}{$row}")->getFont()->setBold(true);
            $ws->getStyle("M{$row}")->applyFromArray($shade);
        }
        $ws->getStyle("A{$top}:{$last}{$row}")->applyFromArray($thin);
        $ws->getStyle('B'.($top + 1).":{$last}{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $ws->getStyle("A{$top}:A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $row += 2;
        $ws->setCellValue("A{$row}", __('qtally.hr.verified_by'));
        for ($i = 0; $i < self::HOURS; $i++) {
            $ws->setCellValue(chr(ord('C') + $i).$row, '—');
        }
        $ws->getStyle("A{$row}:L{$row}")->applyFromArray($thin);
        $ws->getStyle("A{$row}:L{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $ws->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);

        $name = preg_replace('/[^A-Za-z0-9_-]+/', '-', ($r['line'] ?? 'line').'-'.$r['date']).'.xlsx';

        return response()->streamDownload(function () use ($book): void {
            (new Xlsx($book))->save('php://output');
        }, $name, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /** @return array<string, mixed> */
    private function report(Request $request, QtReportApiController $sheets): array
    {
        $this->allowView($request->filled('section') ? (string) $request->input('section') : null);
        $q = $request->validate([
            'date' => ['nullable', 'date'],
            'section' => ['required', Rule::in(QtBook::SECTIONS)],
            'line_id' => ['required', 'string', 'size:26'],
            'job_id' => ['nullable', 'string', 'size:26'],
        ]);
        $c = $this->caller()->companyId;
        $date = CarbonImmutable::parse($q['date'] ?? QtBook::today())->toDateString();
        // The line's day as the tally sheet reads it: targets, jobs, efficiency.
        $sheet = $sheets->sheet($request)->getData(true)['data'];
        $scope = fn ($w) => $w->where('e.company_id', $c)->where('e.section', $q['section'])->where('e.line_id', $q['line_id'])->whereDate('e.production_date', $date)
            ->when($q['job_id'] ?? null, fn ($x, $j) => $x->where('e.job_id', $j));

        $firstAt = DB::table('qt_entries as e')->where($scope)->min('e.occurred_at');
        $hours = DB::table('qt_entries as e')->where($scope)->select('e.hour', 'e.action', DB::raw('count(*) as n'))->groupBy('e.hour', 'e.action')->get();
        $base = $hours->min('hour') ?? 8;
        $idx = fn (int $h) => $h - $base; // Hour 1 is the first hour a piece was checked
        $tags = DB::table('qt_entry_defects as d')->join('qt_entries as e', 'e.id', '=', 'd.entry_id')->where($scope)
            ->select('d.defect_type_id', 'e.hour', DB::raw('count(*) as n'))->groupBy('d.defect_type_id', 'e.hour')->get();

        // Every defect of the section down the side, in the section's own order; one no longer active but tagged that day too.
        $types = DB::table('qt_defect_types')->where('company_id', $c)->where('section', $q['section'])
            ->where(fn ($w) => $w->where('active', true)->orWhereIn('id', $tags->pluck('defect_type_id')))
            ->orderBy('sort_order')->orderBy('name')->get(['id', 'code', 'name', 'name_bn']);
        $bn = app()->getLocale() === 'bn';
        $defects = $types->map(function ($t) use ($tags, $idx, $bn) {
            $row = array_fill(0, self::HOURS, 0);
            foreach ($tags->where('defect_type_id', $t->id) as $x) {
                $i = $idx((int) $x->hour);
                if ($i >= 0 && $i < self::HOURS) {
                    $row[$i] += (int) $x->n;
                }
            }

            return ['code' => $t->code, 'name' => $bn && $t->name_bn ? $t->name_bn : $t->name, 'hours' => $row, 'total' => (int) $tags->where('defect_type_id', $t->id)->sum('n')];
        })->values()->all();

        $per = fn (string $action) => array_map(fn ($i) => (int) $hours->where('hour', $base + $i)->where('action', $action)->sum('n'), range(0, self::HOURS - 1));
        $sum = fn (string $action) => (int) $hours->where('action', $action)->sum('n');
        [$rft, $defect, $rectify, $reject] = [$per('RFT'), $per('DEFECT'), $per('RECTIFY'), $per('REJECT')];
        $tagH = array_map(fn ($i) => (int) $tags->where('hour', $base + $i)->sum('n'), range(0, self::HOURS - 1));
        $checked = array_map(fn ($i) => $rft[$i] + $defect[$i], range(0, self::HOURS - 1));
        $pass = array_map(fn ($i) => min($rft[$i] + $rectify[$i], $checked[$i]), range(0, self::HOURS - 1));
        $dhu = array_map(fn ($i) => $checked[$i] ? round($tagH[$i] / $checked[$i] * 100, 2) : 0, range(0, self::HOURS - 1));
        $tChecked = $sum('RFT') + $sum('DEFECT');
        $tTags = (int) $tags->sum('n');

        $summary = [
            ['key' => 'checked', 'label' => __('qtally.hr.total_checked'), 'hours' => $checked, 'total' => $tChecked],
            ['key' => 'pass', 'label' => __('qtally.hr.total_pass'), 'hours' => $pass, 'total' => min($sum('RFT') + $sum('RECTIFY'), $tChecked)],
            ['key' => 'defective', 'label' => __('qtally.hr.defective_garments'), 'hours' => $defect, 'total' => $sum('DEFECT')],
            ['key' => 'defect', 'label' => __('qtally.hr.total_defect'), 'hours' => $tagH, 'total' => $tTags],
            ['key' => 'rectify', 'label' => __('qtally.hr.total_rectify'), 'hours' => $rectify, 'total' => $sum('RECTIFY')],
            ['key' => 'reject', 'label' => __('qtally.hr.total_reject'), 'hours' => $reject, 'total' => $sum('REJECT')],
            ['key' => 'dhu', 'label' => __('qtally.hr.dhu'), 'hours' => $dhu, 'total' => $tChecked ? round($tTags / $tChecked * 100, 2) : 0],
            ['key' => 'efficiency', 'label' => __('qtally.hr.efficiency'), 'hours' => array_fill(0, self::HOURS, null), 'total' => $sheet['efficiency'] ?? __('qtally.hr.na')],
        ];

        $job = ($q['job_id'] ?? null) ? QtJob::query()->find($q['job_id']) : null;
        $jobs = collect($sheet['jobs'] ?? []);
        $pick = fn (string $k) => $job ? $job->{$k} : $jobs->pluck($k)->filter()->unique()->implode(', ');
        // Run day: the days this line has checked this job (or its jobs) up to this one.
        $runDay = DB::table('qt_entries')->where('company_id', $c)->where('section', $q['section'])->where('line_id', $q['line_id'])
            ->when($job, fn ($w) => $w->where('job_id', $job->id), fn ($w) => $w->whereIn('job_id', $jobs->pluck('id')))
            ->whereDate('production_date', '<=', $date)->distinct()->count('production_date');
        $tz = QtBook::TZ;
        $info = implode(' | ', array_filter([
            __('qtally.hr.section').': '.__('qtally.section.'.$q['section']),
            __('qtally.hr.buyer').': '.($pick('buyer_name') ?: '—'),
            __('qtally.hr.style').': '.($pick('style') ?: '—'),
            __('qtally.hr.job').': '.($pick('job_no') ?: '—'),
            __('qtally.hr.po').': '.($pick('po_no') ?: '—'),
            __('qtally.hr.colour').': '.($pick('color') ?: '—'),
            ($job?->size ?? null) ? __('qtally.hr.size').': '.$job->size : null,
            __('qtally.hr.run_day').': '.$runDay,
            __('qtally.hr.target').': '.($sheet['target'] ?? '—'),
        ]));
        $started = $firstAt ? Clock::hm(CarbonImmutable::parse($firstAt)->setTimezone($tz)->format('H:i')) : '—';
        $now = CarbonImmutable::now($tz);

        return [
            'date' => $date, 'date_label' => CarbonImmutable::parse($date)->format('j F Y'), 'section' => $q['section'],
            'line' => $sheet['line'] ?? null, 'title' => $sheet['line'] ?? '—', 'info' => $info,
            'started' => $started, 'generated' => $now->format('j M Y').', '.Clock::hm($now->format('H:i')),
            'started_line' => __('qtally.hr.started', ['time' => $started]).'  |  '.__('qtally.hr.generated', ['at' => $now->format('j M Y').', '.Clock::hm($now->format('H:i'))]),
            'hour_labels' => array_map(fn ($i) => ['n' => $i + 1, 'clock' => Clock::range(sprintf('%02d:00', ($base + $i) % 24), sprintf('%02d:00', ($base + $i + 1) % 24))], range(0, self::HOURS - 1)),
            'defects' => $defects, 'summary' => $summary,
        ];
    }
}
