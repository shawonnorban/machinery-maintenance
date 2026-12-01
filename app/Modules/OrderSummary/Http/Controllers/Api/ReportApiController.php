<?php

declare(strict_types=1);

namespace App\Modules\OrderSummary\Http\Controllers\Api;

use App\Modules\OrderSummary\Models\OsChange;
use App\Modules\OrderSummary\Models\OsOrder;
use App\Modules\OrderSummary\Support\OrderPending;
use App\Modules\OrderSummary\Support\OrderScope;
use App\Modules\OrderSummary\Support\Sheet;
use App\Shared\Formula\Formula;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Order Summary's dashboard and reports (AnnotechERP 32), over the orders of
 * the user's own buyers: the main dashboard; Norban's LDD and RFI Pending
 * Summaries (what is still open — fabric or trims booking, base hanger, black
 * seal, FFP/GSS — against the LDD/ETD or RFI/SD date, most urgent first);
 * Buyer Month Wise (buyer → department → month: quantity, styles, value);
 * and the Audit Log (every save, cell by cell).
 */
class ReportApiController extends ApiController
{
    public const PENDING_TYPES = OrderPending::TYPES;

    public function dashboard(): JsonResponse
    {
        $this->allow('ordersummary.view');
        $sheet = new Sheet($this->caller()->companyId, $this->caller()->user);
        $rows = $this->rows($sheet);
        $open = $rows->reject(fn ($v) => $this->shipped($v));
        $bucket = function (array $v): string {
            $d = Formula::num($v['days_left_in_hand'] ?? null);

            return $d === null ? 'none' : ($d < 0 ? 'overdue' : ($d <= 7 ? 'week' : ($d <= 30 ? 'month' : 'later')));
        };
        $byBuyer = $rows->groupBy(fn ($v) => $v['buyer'] ?? '')->map(fn ($g, $b) => [
            'buyer' => $b, 'orders' => $g->count(), 'qty' => $this->sum($g, 'quantity_pcs'), 'value' => $this->sum($g, 'fob_value'),
            'shipped' => $g->filter(fn ($v) => $this->shipped($v))->count(),
        ])->sortByDesc('value')->values();
        $byMonth = $rows->groupBy(fn ($v) => substr((string) ($v['po_wise_ldd_etd'] ?? ''), 0, 7))->map(fn ($g, $m) => [
            'month' => $m, 'orders' => $g->count(), 'qty' => $this->sum($g, 'quantity_pcs'), 'value' => $this->sum($g, 'fob_value'),
        ])->sortKeys()->values();
        $users = DB::table('users')->pluck('name', 'id');

        return ApiResponse::ok([
            'totals' => [
                'orders' => $rows->count(), 'styles' => $rows->flatMap(fn ($v) => (array) ($v['style_number_name'] ?? []))->unique()->count(),
                'qty' => $this->sum($rows, 'quantity_pcs'), 'value' => $this->sum($rows, 'fob_value'),
                'shipped' => $rows->count() - $open->count(), 'shipout_value' => $this->sum($rows, 'shipout_value_usd'),
            ],
            // Styles, not rows (user, 2026-11-23): a style with several open rows in a bucket counts once there.
            'days_left' => collect(['overdue', 'week', 'month', 'later', 'none'])->mapWithKeys(fn ($b) => [$b => $open->filter(fn ($v) => $bucket($v) === $b)
                ->pipe(fn ($g) => $this->styleCount($g))]),
            'days_left_filters' => $this->daysLeftFilters($open),
            'by_buyer' => $byBuyer, 'by_month' => $byMonth,
            // Styles, not rows (user, 2026-11-23), as the days-left card.
            'pending' => collect(self::PENDING_TYPES)->mapWithKeys(fn ($t) => [$t => $this->styleCount($this->pendingRows($open, $t, 'po_wise_ldd_etd')->pluck('values'))]),
            'recent' => OsChange::query()->whereIn('order_id', $this->scoped()->select('id'))->where('kind', '!=', 'RECALC')
                ->orderByDesc('changed_at')->limit(300)->get()->groupBy('batch')->take(8)->map(fn ($g) => [
                    'at' => $g->first()->changed_at?->toIso8601String(), 'kind' => $g->first()->kind, 'by' => $users[$g->first()->changed_by] ?? null,
                    'orders' => $g->pluck('order_id')->unique()->count(), 'cells' => $g->whereNotNull('column_key')->count(),
                ])->values(),
        ]);
    }

    /** Each pending report's own cells, shown beside its rows (the dates whose blank makes it pending first). */
    public const PENDING_DETAILS = [
        'fabric_booking_pending' => ['fabric_booking_date', 'fabric_status'],
        'trims_booking_pending' => ['trims_booking_date', 'trims_status'],
        'base_hanger_pending' => ['base_hanger_submit_date', 'base_hanger_approv_date', 'base_hanger_status'],
        'black_seal_pending' => ['black_ss_fit_submit_date', 'black_ss_fit_approv_date', 'black_ss_fit_status'],
        'ffp_gss_pending' => ['gss_pp_submit_date', 'gss_pp_comments_date', 'gss_pp_status', 'ffp_status', 'ffp_date'],
    ];

    /** Pending Summary's filters, many values each: query name => sheet column(s). */
    private const PENDING_FILTERS = [
        'buyer' => ['buyer'], 'order_type' => ['order_type'], 'season' => ['season_quarter'], 'department' => ['department'], 'item' => ['item'],
        'factory' => ['factory'], 'merchandiser' => ['marketing_merchandiser', 'production_merchandiser'],
    ];

    private const URGENCIES = ['critical', 'high', 'medium', 'low', 'none'];

    /**
     * Pending Summary (user, 2026-12-01: LDD and RFI wise in one page): every
     * open order with something pending, for each of the five reports at once
     * (a tab opens without asking again) — days left to LDD/ETD or RFI/SD
     * (`basis`), urgency, what is pending and the report's own cells; counts
     * by urgency, totals and each buyer's subtotal. Filters, many values each:
     * buyer, order_type, season, department, item, factory, merchandiser,
     * urgency; from / to on the basis date.
     */
    public function pendingSummary(Request $request): JsonResponse
    {
        $this->allow('ordersummary.report');

        return ApiResponse::ok($this->pendingData($request));
    }

    /** Pending Summary → Excel: the open tab's report (`type`) with the page's own filters, a buyer's rows under its name and subtotal. */
    public function pendingSummaryExport(Request $request): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $this->allow('ordersummary.report');
        $data = $this->pendingData($request);
        $type = $data['type'];
        $report = $data['reports'][$type];
        $details = $data['details'][$type];
        $date = $data['basis'] === 'rfi' ? 'RFI/SD' : 'LDD/ETD';
        $urgency = ['critical' => 'Critical (≤7 days)', 'high' => 'High (8–15)', 'medium' => 'Medium (16–30)', 'low' => 'Low (30+)', 'none' => 'No date'];
        $pending = ['booking' => 'Booking date missing', 'status' => 'Status not done', 'submission' => 'Submission date missing', 'approval' => 'Approval date missing',
            'gss_submission' => 'GSS submission date missing', 'gss_comments' => 'GSS comments date missing', 'ffp' => 'FFP not approved'];
        $titles = ['fabric_booking_pending' => 'Fabric Booking Pending', 'trims_booking_pending' => 'Trims Booking Pending', 'base_hanger_pending' => 'Base Hanger Pending',
            'black_seal_pending' => 'Black Seal / Fit Pending', 'ffp_gss_pending' => 'FFP / GSS Pending'];

        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet;
        $ws = $book->getActiveSheet();
        $ws->setTitle('Pending Summary');
        $head = ['Urgency', 'Buyer', 'Dept', 'Item', 'Style', 'Job No', 'PO Number', $date, 'Days', 'Pending', ...collect($details)->pluck('label')->all(), 'Quantity (PCS)', 'FOB Value', 'Merchandiser'];
        $last = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($head));
        $ws->setCellValue('A1', 'Pending Summary — '.$titles[$type].' ('.$date.' wise)');
        $ws->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $ws->setCellValue('A2', 'Printed '.now(Sheet::TIMEZONE)->format('d-M-Y h:i A').' · '.$report['summary']['orders'].' orders · '.$report['summary']['styles'].' styles');
        $ws->fromArray($head, null, 'A4');
        $ws->getStyle("A4:{$last}4")->applyFromArray(['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '4F46E5']]]);
        $r = 5;
        $qtyCol = count($head) - 2;
        foreach (collect($report['rows'])->groupBy('buyer')->sortKeys() as $buyer => $group) {
            $ws->setCellValue("A{$r}", $buyer !== '' ? $buyer : '—');
            $ws->getStyle("A{$r}:{$last}{$r}")->applyFromArray(['font' => ['bold' => true], 'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'EEF2FF']]]);
            $r++;
            foreach ($group as $row) {
                $days = $row['days'] === null ? '' : ($row['days'] < 0 ? abs($row['days']).' days over' : $row['days'].' days left');
                $line = [$urgency[$row['urgency']], $row['buyer'], $row['department'], $row['item'], $row['style'], $row['job_no'], $row['po'], $row['date'], $days, $pending[$row['pending']] ?? $row['pending']];
                foreach ($details as $d) {
                    $line[] = (string) ($row['details'][$d['key']] ?? '');
                }
                array_push($line, $row['qty'], $row['value'], $row['merchandiser']);
                $ws->fromArray($line, null, "A{$r}");
                foreach ($details as $i => $d) {
                    if ($d['date'] && blank($row['details'][$d['key']] ?? null)) {
                        $ws->getStyle(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(11 + $i).$r)->getFill()->setFillType('solid')->getStartColor()->setRGB('FEE2E2');
                    }
                }
                if ($row['days'] !== null && $row['days'] < 0) {
                    $ws->getStyle("I{$r}")->getFont()->setBold(true)->getColor()->setRGB('DC2626');
                }
                $r++;
            }
            $sub = collect($report['buyers'])->firstWhere('buyer', $buyer);
            $ws->setCellValue("B{$r}", 'Subtotal — '.($sub['orders'] ?? 0).' orders, '.($sub['styles'] ?? 0).' styles');
            $ws->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($qtyCol).$r, $sub['qty'] ?? 0);
            $ws->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($qtyCol + 1).$r, $sub['value'] ?? 0);
            $ws->getStyle("A{$r}:{$last}{$r}")->getFont()->setBold(true);
            $r += 2;
        }
        $ws->setCellValue("B{$r}", 'Grand Total — '.$report['summary']['orders'].' orders, '.$report['summary']['styles'].' styles');
        $ws->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($qtyCol).$r, $report['summary']['qty']);
        $ws->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($qtyCol + 1).$r, $report['summary']['value']);
        $ws->getStyle("A{$r}:{$last}{$r}")->applyFromArray(['font' => ['bold' => true], 'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'E0E7FF']]]);
        $qtyL = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($qtyCol);
        $valL = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($qtyCol + 1);
        $ws->getStyle("{$qtyL}5:{$qtyL}{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $ws->getStyle("{$valL}5:{$valL}{$r}")->getNumberFormat()->setFormatCode('"$"#,##0.00');
        foreach (range(1, count($head)) as $c) {
            $ws->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c))->setAutoSize(true);
        }
        $ws->freezePane('A5');
        $path = tempnam(sys_get_temp_dir(), 'ospend');
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);

        return response()->download($path, 'Pending-Summary-'.str_replace('_pending', '', $type).'-'.$data['basis'].'-'.now(Sheet::TIMEZONE)->format('Ymd').'.xlsx')->deleteFileAfterSend();
    }

    /** @return array<string, mixed> Pending Summary's answer (the page and its Excel). */
    private function pendingData(Request $request): array
    {
        $keys = [...array_keys(self::PENDING_FILTERS), 'urgency'];
        foreach ($keys as $k) {
            if ($request->has($k) && ! is_array($request->input($k))) {
                $request->merge([$k => [$request->input($k)]]);
            }
        }
        $data = $request->validate([
            'basis' => ['nullable', Rule::in(['ldd', 'rfi'])], 'type' => ['nullable', Rule::in(self::PENDING_TYPES)],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
            ...collect($keys)->flatMap(fn ($k) => [$k => ['nullable', 'array', 'max:500'], "{$k}.*" => ['string', 'max:200']])->all(),
        ]);
        $basis = $data['basis'] ?? 'ldd';
        $date = $basis === 'rfi' ? 'po_wise_rfi_sd' : 'po_wise_ldd_etd';
        $sheet = new Sheet($this->caller()->companyId, $this->caller()->user);
        $text = fn ($v) => trim(Formula::text($v ?? ''));
        $open = $this->rows($sheet)->reject(fn ($v) => $this->shipped($v))->values();
        $rows = $open
            ->filter(fn ($v) => empty($data['from']) || ($v[$date] ?? '') >= $data['from'])
            ->filter(fn ($v) => empty($data['to']) || (($v[$date] ?? '') !== '' && $v[$date] <= $data['to']));
        foreach (self::PENDING_FILTERS as $param => $columns) {
            $want = array_values(array_filter(array_map('strval', $data[$param] ?? []), fn ($w) => $w !== ''));
            if ($want !== []) {
                $rows = $rows->filter(fn ($v) => collect($columns)->contains(fn ($c) => in_array($text($v[$c] ?? null), $want, true)));
            }
        }
        $urgencies = array_values(array_intersect(self::URGENCIES, $data['urgency'] ?? []));
        $today = Formula::day(Sheet::today());
        $join = fn ($v) => implode(', ', array_filter(array_map(fn ($x) => trim((string) $x), (array) ($v ?? []))));

        $reports = [];
        foreach (self::PENDING_TYPES as $type) {
            $details = self::PENDING_DETAILS[$type];
            $list = OrderPending::rows($rows, $type)->map(function ($p) use ($date, $today, $details, $join, $text) {
                $v = $p['values'];
                $day = isset($v[$date]) ? Formula::day($v[$date]) : null;
                $days = $day !== null ? $day - $today : null;

                return [
                    'serial_no' => $v['serial_no'] ?? null, 'buyer' => $text($v['buyer'] ?? null), 'department' => $text($v['department'] ?? null), 'item' => $text($v['item'] ?? null),
                    'season' => $text($v['season_quarter'] ?? null), 'factory' => $text($v['factory'] ?? null),
                    'style' => $join($v['style_number_name'] ?? null), 'job_no' => $join($v['job_no'] ?? null), 'po' => $join($v['po_number'] ?? null),
                    'date' => $v[$date] ?? null, 'days' => $days,
                    'urgency' => $days === null ? 'none' : ($days <= 7 ? 'critical' : ($days <= 15 ? 'high' : ($days <= 30 ? 'medium' : 'low'))),
                    'pending' => $p['pending'], 'status' => $p['status'],
                    'qty' => Formula::num($v['quantity_pcs'] ?? null), 'value' => Formula::num($v['fob_value'] ?? null),
                    'details' => collect($details)->mapWithKeys(fn ($k) => [$k => is_array($v[$k] ?? null) ? $join($v[$k]) : ($v[$k] ?? null)])->all(),
                    'merchandiser' => $text($v['marketing_merchandiser'] ?? null) ?: $text($v['production_merchandiser'] ?? null),
                ];
            });
            $counts = collect(self::URGENCIES)->mapWithKeys(fn ($u) => [$u => $list->where('urgency', $u)->count()]);
            if ($urgencies !== []) {
                $list = $list->whereIn('urgency', $urgencies);
            }
            $list = $list->sortBy(fn ($r) => [$r['days'] ?? PHP_INT_MAX, $r['buyer'], $r['serial_no']])->values();
            $styles = fn ($g) => $g->flatMap(fn ($r) => explode(', ', (string) $r['style']))->filter()->unique()->count();
            $reports[$type] = [
                'rows' => $list,
                'counts' => $counts,
                'summary' => ['orders' => $list->count(), 'styles' => $styles($list), 'qty' => round((float) $list->sum('qty'), 2), 'value' => round((float) $list->sum('value'), 2)],
                'buyers' => $list->groupBy('buyer')->sortKeys()->map(fn ($g, $b) => ['buyer' => (string) $b, 'orders' => $g->count(), 'styles' => $styles($g), 'qty' => round((float) $g->sum('qty'), 2), 'value' => round((float) $g->sum('value'), 2)])->values(),
            ];
        }
        $distinct = fn (array $columns) => $open->flatMap(fn ($v) => array_map(fn ($c) => $text($v[$c] ?? null), $columns))->filter(fn ($x) => $x !== '')->unique()->sort()->values();

        return [
            'basis' => $basis, 'type' => $data['type'] ?? ($basis === 'rfi' ? 'trims_booking_pending' : 'fabric_booking_pending'), 'types' => self::PENDING_TYPES,
            'reports' => $reports,
            'details' => collect(self::PENDING_DETAILS)->map(fn ($keys) => collect($keys)->map(fn ($k) => ['key' => $k, 'label' => $sheet->column($k)?->label ?? $k, 'date' => str_ends_with($k, '_date')])->values()),
            'options' => collect(self::PENDING_FILTERS)->map(fn ($columns) => $distinct($columns)),
        ];
    }

    /** LDD (or RFI) wise Pending Summary. */
    public function pending(Request $request, string $basis): JsonResponse
    {
        $this->allow('ordersummary.report');
        $data = $request->validate(['type' => ['nullable', Rule::in(self::PENDING_TYPES)], 'buyer' => ['nullable', 'string', 'max:120'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $sheet = new Sheet($this->caller()->companyId, $this->caller()->user);
        $date = $basis === 'rfi' ? 'po_wise_rfi_sd' : 'po_wise_ldd_etd';
        $type = $data['type'] ?? ($basis === 'rfi' ? 'trims_booking_pending' : 'fabric_booking_pending');
        $rows = $this->rows($sheet)->reject(fn ($v) => $this->shipped($v))
            ->filter(fn ($v) => empty($data['buyer']) || ($v['buyer'] ?? null) === $data['buyer'])
            ->filter(fn ($v) => empty($data['from']) || ($v[$date] ?? '') >= $data['from'])
            ->filter(fn ($v) => empty($data['to']) || (($v[$date] ?? '') !== '' && $v[$date] <= $data['to']));
        $today = Formula::day(Sheet::today());
        $list = $this->pendingRows($rows, $type, $date)->map(function ($p) use ($date, $today) {
            $v = $p['values'];
            $days = isset($v[$date]) && Formula::day($v[$date]) !== null ? Formula::day($v[$date]) - $today : null;

            return [
                'serial_no' => $v['serial_no'] ?? null, 'buyer' => $v['buyer'] ?? null, 'item' => $v['item'] ?? null,
                'style' => implode(', ', (array) ($v['style_number_name'] ?? [])), 'job_no' => implode(', ', (array) ($v['job_no'] ?? [])),
                'po' => implode(', ', (array) ($v['po_number'] ?? [])), 'date' => $v[$date] ?? null, 'days' => $days,
                'urgency' => $days === null ? 'none' : ($days <= 7 ? 'critical' : ($days <= 15 ? 'high' : ($days <= 30 ? 'medium' : 'low'))),
                'pending' => $p['pending'], 'qty' => Formula::num($v['quantity_pcs'] ?? null), 'value' => Formula::num($v['fob_value'] ?? null), 'status' => $p['status'],
            ];
        })->sortBy(fn ($r) => $r['days'] ?? PHP_INT_MAX)->values();

        return ApiResponse::ok([
            'type' => $type, 'types' => self::PENDING_TYPES, 'rows' => $list,
            'summary' => ['critical' => $list->where('urgency', 'critical')->count(), 'high' => $list->where('urgency', 'high')->count(), 'medium' => $list->where('urgency', 'medium')->count(), 'low' => $list->whereIn('urgency', ['low', 'none'])->count(),
                'qty' => $list->sum('qty'), 'value' => round((float) $list->sum('value'), 2), 'styles' => $this->styleCount($this->pendingRows($rows, $type, $date)->pluck('values'))],
            'buyers' => $this->rows($sheet)->pluck('buyer')->filter()->unique()->sort()->values(),
        ]);
    }

    /**
     * Buyer Month Wise's reports (user, 2026-12-01 — the pivots of the
     * company's own book): each buyer, then its rows by one column, by month
     * of LDD/ETD or RFI/SD. Every report counts Quantity (PCS) and Styles;
     * Buyer + Dept and Buyer + Item add Order Value, Buyer + Dept the Yarn
     * Purchase Balance Value.
     */
    public const BUYER_MONTH_VIEWS = [
        'dept' => 'department', 'item' => 'item', 'order_type' => 'order_type', 'base_hanger' => 'base_hanger_status',
        'fit' => 'black_ss_fit_status', 'ffp' => 'ffp_status', 'fabric' => 'fabric_status', 'trims' => 'trims_status',
    ];

    /** The filters Buyer Month Wise takes, many values each: query name => sheet column. */
    private const BUYER_MONTH_FILTERS = ['buyer' => 'buyer', 'shipment_status' => 'shipment_status', 'order_type' => 'order_type', 'season' => 'season_quarter'];

    /**
     * Buyer Month Wise: buyer → its rows by each report's column → month (YYYY-MM), by LDD/ETD or RFI/SD;
     * all eight reports in one answer (`view` only names the tab to open). Filters, many values each:
     * year[], buyer[], shipment_status[], order_type[], season[].
     */
    public function buyerMonth(Request $request, string $basis): JsonResponse
    {
        $this->allow('ordersummary.report');
        // One value given plainly (?year=2026) is a list of one.
        foreach (['year', ...array_keys(self::BUYER_MONTH_FILTERS)] as $k) {
            if ($request->has($k) && ! is_array($request->input($k))) {
                $request->merge([$k => [$request->input($k)]]);
            }
        }
        $many = ['nullable', 'array', 'max:500'];
        $data = $request->validate([
            'view' => ['nullable', Rule::in(array_keys(self::BUYER_MONTH_VIEWS))],
            'year' => $many, 'year.*' => ['integer', 'min:2000', 'max:2100'],
            ...collect(array_keys(self::BUYER_MONTH_FILTERS))->flatMap(fn ($k) => [$k => $many, "{$k}.*" => ['string', 'max:200']])->all(),
        ]);
        $view = $data['view'] ?? 'dept';
        $sheet = new Sheet($this->caller()->companyId, $this->caller()->user);
        $date = $basis === 'rfi' ? 'po_wise_rfi_sd' : 'po_wise_ldd_etd';
        $all = $this->rows($sheet);
        $text = fn ($v) => trim(Formula::text($v ?? ''));
        $years = array_values(array_unique(array_map('strval', $data['year'] ?? []))) ?: [(string) now(Sheet::TIMEZONE)->year];
        sort($years);
        $rows = $all->filter(fn ($v) => in_array(substr((string) ($v[$date] ?? ''), 0, 4), $years, true));
        foreach (self::BUYER_MONTH_FILTERS as $param => $column) {
            $want = array_values(array_filter(array_map('strval', $data[$param] ?? []), fn ($w) => $w !== ''));
            if ($want !== []) {
                $rows = $rows->filter(fn ($v) => in_array($text($v[$column] ?? null), $want, true));
            }
        }
        $month = fn ($v) => substr((string) $v[$date], 0, 7);
        $cell = fn (Collection $g) => [
            'qty' => $this->sum($g, 'quantity_pcs'), 'styles' => $this->styleCount($g), 'value' => $this->sum($g, 'fob_value'), 'yarn' => $this->sum($g, 'yarn_purchase_balance_value'),
        ];
        $byMonth = fn (Collection $g) => $g->groupBy($month)->map($cell);
        // Every report at once (user, 2026-12-01: a tab must open at once): the buyer rows are the same in all
        // of them, only the rows under each buyer differ — `groups` holds them per report.
        $groupsOf = fn (Collection $g, string $column) => $g->groupBy(fn ($v) => $text($v[$column] ?? null))->sortKeys()
            ->map(fn ($d, $name) => ['name' => (string) $name, 'total' => $cell($d), 'months' => $byMonth($d)])->values();
        $buyers = $rows->groupBy(fn ($v) => $text($v['buyer'] ?? null))->sortKeys()->map(fn ($g, $b) => [
            'buyer' => $b, 'total' => $cell($g), 'months' => $byMonth($g),
            'groups' => collect(self::BUYER_MONTH_VIEWS)->map(fn ($column) => $groupsOf($g, $column)),
        ])->values();
        $distinct = fn (string $column) => $all->map(fn ($v) => $text($v[$column] ?? null))->filter(fn ($v) => $v !== '')->unique()->sort()->values();

        return ApiResponse::ok([
            'basis' => $basis, 'view' => $view, 'views' => array_keys(self::BUYER_MONTH_VIEWS), 'years_picked' => array_map('intval', $years),
            'columns' => collect($years)->flatMap(fn ($y) => array_map(fn ($m) => sprintf('%s-%02d', $y, $m), range(1, 12)))->values(),
            'buyers' => $buyers, 'total' => $cell($rows), 'months' => $byMonth($rows),
            'years' => $all->map(fn ($v) => substr((string) ($v[$date] ?? ''), 0, 4))->filter()->unique()->sortDesc()->values(),
            'options' => ['buyer' => $distinct('buyer'), 'shipment_status' => $distinct('shipment_status'), 'order_type' => $distinct('order_type'), 'season' => $distinct('season_quarter')],
        ]);
    }

    /** Audit Log: saves, newest first, each with its changed cells. */
    public function audit(Request $request): JsonResponse
    {
        $this->allow('ordersummary.view');
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'kind' => ['nullable', Rule::in(['CREATE', 'EDIT', 'DELETE', 'RECALC'])], 'user' => ['nullable', 'string', 'size:26'], 'q' => ['nullable', 'string', 'max:120'], 'page' => ['nullable', 'integer', 'min:1']]);
        $sheet = new Sheet($this->caller()->companyId);
        $labels = $sheet->columns->pluck('label', 'key');
        $users = DB::table('users')->pluck('name', 'id');
        $base = OsChange::query()->whereIn('order_id', $this->scoped(true)->select('id'))
            ->when($data['kind'] ?? null, fn ($q, $k) => $q->where('kind', $k))
            ->when($data['user'] ?? null, fn ($q, $u) => $q->where('changed_by', $u))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->whereRaw("(changed_at at time zone 'Asia/Dhaka')::date >= ?", [$d]))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->whereRaw("(changed_at at time zone 'Asia/Dhaka')::date <= ?", [$d]))
            ->when($data['q'] ?? null, fn ($q, $s) => $q->whereIn('order_id', OsOrder::withTrashed()->whereRaw('LOWER("values"::text) LIKE ?', ['%'.mb_strtolower(addcslashes($s, '\\%_')).'%'])->select('id')));
        $batches = (clone $base)->toBase()->selectRaw('batch, order_id, max(changed_at) as at')->groupBy('batch', 'order_id')->orderByDesc('at')->paginate(50, ['*'], 'page', (int) ($data['page'] ?? 1));
        $cells = (clone $base)->whereIn('batch', collect($batches->items())->pluck('batch'))->get()->groupBy(fn ($c) => $c->batch.'|'.$c->order_id);
        $orders = OsOrder::withTrashed()->whereKey(collect($batches->items())->pluck('order_id'))->get()->keyBy('id');

        return ApiResponse::ok([
            'entries' => collect($batches->items())->map(function ($b) use ($cells, $orders, $labels, $users) {
                $g = $cells[$b->batch.'|'.$b->order_id] ?? collect();
                $o = $orders[$b->order_id] ?? null;
                $v = $o?->values ?? [];

                return [
                    'at' => $g->first()?->changed_at?->toIso8601String(), 'kind' => $g->first()?->kind, 'by' => $users[$g->first()?->changed_by] ?? null,
                    'serial_no' => $o?->serial_no, 'order' => trim(implode(' / ', array_filter([implode(', ', (array) ($v['style_number_name'] ?? [])), implode(', ', (array) ($v['job_no'] ?? []))]))),
                    'buyer' => $v['buyer'] ?? null, 'deleted' => (bool) $o?->trashed(),
                    'cells' => $g->whereNotNull('column_key')->map(fn ($c) => ['column' => $labels[$c->column_key] ?? $c->column_key, 'old' => $c->old_value, 'new' => $c->new_value])->values(),
                ];
            })->values(),
            'page' => ['current' => $batches->currentPage(), 'last' => $batches->lastPage(), 'total' => $batches->total()],
            'users' => OsChange::query()->distinct()->pluck('changed_by')->filter()->map(fn ($id) => ['value' => $id, 'label' => $users[$id] ?? $id])->values(),
        ]);
    }

    /* ── Helpers ────────────────────────────────────────────────────── */

    private function scoped(bool $withTrashed = false): Builder
    {
        $query = $withTrashed ? OsOrder::withTrashed() : OsOrder::query();
        $me = $this->caller()->auditUserId();
        $scope = $me === null ? null : OrderScope::buyerIds($me, $this->caller()->can('ordersummary.view_all'));
        if ($scope !== null) {
            // Only one's own buyers' rows (user, 2026-11-29: no more "rows I entered" for another buyer — saving one is refused).
            $query->whereIn('buyer_id', $scope);
        }

        return $query;
    }

    /** Every scoped order's values as the sheet reads them (day-dependent columns included). */
    private function rows(Sheet $sheet): Collection
    {
        static $cache = [];
        $key = spl_object_id($sheet);

        return $cache[$key] ??= $this->scoped()->get()->map(fn (OsOrder $o) => $sheet->read($o))->values();
    }

    /**
     * Each days-left bucket as the sheet's own filters, so a click lists exactly the orders it counted:
     * a Days Left In Hand range (or its blanks) — the column itself, worked out for today — and "open"
     * as the Shipment Status values not shipped.
     *
     * @param  Collection<int, array>  $open
     * @return array<string, list<array{0: string, 1: string}>> query pairs per bucket
     */
    private function daysLeftFilters(Collection $open): array
    {
        $status = $open->map(fn ($v) => trim((string) ($v['shipment_status'] ?? '')))->unique()->sort()->values()
            ->map(fn ($s) => ['f[shipment_status][]', $s])->all();
        $range = fn (?int $from, ?int $to) => array_values(array_filter([
            $from === null ? null : ['r[days_left_in_hand][from]', (string) $from],
            $to === null ? null : ['r[days_left_in_hand][to]', (string) $to],
        ]));

        return [
            'overdue' => [...$status, ...$range(null, -1)],
            'week' => [...$status, ...$range(0, 7)],
            'month' => [...$status, ...$range(8, 30)],
            'later' => [...$status, ...$range(31, null)],
            'none' => [...$status, ['f[days_left_in_hand][]', '']],
        ];
    }

    /** How many styles the rows hold (each name of Style Number / Name once). @param  Collection<int, array>  $rows */
    private function styleCount(Collection $rows): int
    {
        return $rows->flatMap(fn ($v) => (array) ($v['style_number_name'] ?? []))->map(fn ($s) => trim((string) $s))->filter(fn ($s) => $s !== '')->unique()->count();
    }

    private function shipped(array $v): bool
    {
        return OrderPending::shipped($v);
    }

    private function sum(Collection $rows, string $key): float
    {
        return round((float) $rows->sum(fn ($v) => Formula::num($v[$key] ?? null) ?? 0), 2);
    }

    /** @return Collection<int, array{values: array, pending: string, status: ?string}> */
    private function pendingRows(Collection $rows, string $type, string $date): Collection
    {
        return OrderPending::rows($rows, $type);
    }
}
