<?php

declare(strict_types=1);

namespace App\Modules\PreBudget\Http\Controllers\Api;

use App\Modules\PreBudget\Http\Controllers\Api\Concerns\FindsBudgets;
use App\Modules\PreBudget\Models\PbBudget;
use App\Modules\PreBudget\Models\PbChange;
use App\Modules\PreBudget\Support\AccessoryReport;
use App\Modules\PreBudget\Support\BudgetApproval;
use App\Modules\PreBudget\Support\BudgetReport;
use App\Modules\PreBudget\Support\BudgetSheet;
use App\Modules\PreBudget\Support\OrderLink;
use App\Modules\PreBudget\Support\YarnReport;
use App\Shared\Formula\Formula;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pre-Budget → Reports (user, 2026-11-29): Budget Report, Yarn Report, Short
 * and Excess Purchase, Accessories Report, Approval Report, Monthly Summary
 * and the Audit Log (admins only). The budgets this person reaches, Approved
 * unless other statuses are asked for (Approval Report: every budget sent;
 * Audit Log: every change). Each report gives all its views at once, so its
 * tabs switch without a reload, and has an Excel twin (`…/export?view=`).
 */
class ReportApiController extends ApiController
{
    use FindsBudgets;

    private const FILTERS = ['buyer', 'factory', 'item', 'style', 'job_no', 'budget_no'];

    private const QTY = ['order_qty', 'required', 'from_stock', 'purchase', 'excess', 'need', 'diff', 'qty', 'budgets', 'styles', 'items', 'suppliers', 'sent', 'approved', 'pending', 'returned', 'rejected'];

    /* ── Budget Report ─────────────────────────────────────────────── */

    public function budget(Request $request): JsonResponse
    {
        $this->allowEither('prebudget.view', 'prebudget.create');
        [$rows, $all, $statuses] = $this->budgetRows($request);
        $views = [];
        foreach (BudgetReport::VIEWS as $v) {
            $views[$v] = BudgetReport::group($rows, $v);
        }

        return ApiResponse::ok([
            'statuses' => $statuses, 'all_statuses' => BudgetReport::STATUSES, 'options' => $this->options($all, self::FILTERS),
            'views' => $views, 'totals' => BudgetReport::totals($rows),
            'counts' => ['budgets' => count(array_unique(array_column($rows, 'budget_no'))), 'rows' => count($rows)],
        ]);
    }

    public function budgetExport(Request $request): StreamedResponse
    {
        $this->allowEither('prebudget.view', 'prebudget.create');
        $this->allow('prebudget.export');
        $view = $this->pick($request, BudgetReport::VIEWS, 'budget');
        [$rows, , $statuses] = $this->budgetRows($request);
        $lead = match ($view) {
            'factory' => ['factory', 'buyer', 'budgets', 'styles'],
            'budget' => ['budget_no', 'buyer', 'style', 'date', 'shipment', 'status'],
            'style' => ['style', 'buyer', 'budget_no', 'job_no'],
            'job' => ['job_no', 'buyer', 'style'],
            default => ['item', 'buyer', 'budgets', 'styles'],
        };
        $totals = BudgetReport::totals($rows);
        $figures = array_values(array_filter(BudgetReport::COLUMNS, fn ($f) => ($f !== 'woven_value' || $totals['woven_value'] > 0) && ($f !== 'net_fob' || abs($totals['net_fob'] - $totals['fob_value']) > 0.005)));

        return $this->book('Budget-Report-'.$view, __('prebudget.rp.budget_title').' — '.__("prebudget.rp.view.{$view}"), $this->countingLine($statuses), $lead, $figures, BudgetReport::group($rows, $view), $totals);
    }

    /* ── Yarn Report ───────────────────────────────────────────────── */

    public function yarn(Request $request): JsonResponse
    {
        $this->allowEither('prebudget.view', 'prebudget.create');
        [$budgets, $all, $statuses] = $this->counted($request);
        $rows = $this->yarnRows($budgets);
        $views = [];
        foreach (YarnReport::VIEWS as $v) {
            $views[$v] = YarnReport::group($rows, $v);
        }

        return ApiResponse::ok(['statuses' => $statuses, 'all_statuses' => BudgetReport::STATUSES, 'options' => $this->budgetOptions($all),
            'views' => $views, 'totals' => YarnReport::totals($rows), 'counts' => ['budgets' => $budgets->count()]]);
    }

    public function yarnExport(Request $request): StreamedResponse
    {
        $this->allowEither('prebudget.view', 'prebudget.create');
        $this->allow('prebudget.export');
        $view = $this->pick($request, YarnReport::VIEWS, 'yarn_count');
        [$budgets, , $statuses] = $this->counted($request);
        $rows = $this->yarnRows($budgets);

        return $this->book('Yarn-Report-'.$view, __('prebudget.rp.yarn_title').' — '.__("prebudget.rp.yview.{$view}"), $this->countingLine($statuses),
            [$view, 'budgets', 'styles'], [...YarnReport::FIGURES, 'diff_pct', 'avg_price'], YarnReport::group($rows, $view), YarnReport::totals($rows));
    }

    /* ── Short / Excess Purchase ───────────────────────────────────── */

    public function purchases(Request $request, string $kind): JsonResponse
    {
        $this->allowEither('prebudget.view', 'prebudget.create');
        abort_unless(in_array($kind, ['short', 'excess'], true), 404);
        [$budgets, $all, $statuses] = $this->counted($request);
        $rows = $this->purchaseRows($budgets, $kind);

        return ApiResponse::ok(['statuses' => $statuses, 'all_statuses' => BudgetReport::STATUSES, 'options' => $this->budgetOptions($all), 'rows' => $rows,
            'totals' => ['qty_kg' => round(array_sum(array_map(fn ($r) => $r['unit'] === 'kg' ? $r['qty'] : 0, $rows)), 3),
                'qty_yds' => round(array_sum(array_map(fn ($r) => $r['unit'] === 'yds' ? $r['qty'] : 0, $rows)), 3), 'value' => round(array_sum(array_column($rows, 'value')), 2)]]);
    }

    public function purchasesExport(Request $request, string $kind): StreamedResponse
    {
        $this->allowEither('prebudget.view', 'prebudget.create');
        $this->allow('prebudget.export');
        abort_unless(in_array($kind, ['short', 'excess'], true), 404);
        [$budgets, , $statuses] = $this->counted($request);
        $rows = array_map(fn ($r) => ['type' => __("prebudget.budget.section.{$r['type']}"), 'action' => $r['action'] ? __("prebudget.rp.action.{$r['action']}") : null, 'updated_at' => $r['updated_at'] ? substr($r['updated_at'], 0, 10) : null] + $r, $this->purchaseRows($budgets, $kind));
        $lead = ['budget_no', 'buyer', 'styles', 'status', 'type', 'yarn_count', 'composition', 'fabric_type', 'unit'];
        $figures = $kind === 'short' ? ['need', 'purchase', 'qty', 'action', 'price', 'value', 'updated_at', 'by'] : ['need', 'purchase', 'qty', 'price', 'value', 'updated_at', 'by'];

        return $this->book(ucfirst($kind).'-Purchase', __("prebudget.rp.{$kind}_title"), $this->countingLine($statuses), $lead, $figures, $rows, ['value' => round(array_sum(array_column($rows, 'value')), 2)]);
    }

    /* ── Accessories Report ────────────────────────────────────────── */

    public function accessories(Request $request): JsonResponse
    {
        $this->allowEither('prebudget.view', 'prebudget.create');
        [$budgets, $all, $statuses] = $this->counted($request);
        $rows = $budgets->flatMap(fn (PbBudget $b) => AccessoryReport::rows($b))->all();
        $views = [];
        foreach (AccessoryReport::VIEWS as $v) {
            $views[$v] = AccessoryReport::group($rows, $v);
        }
        $styleTotals = AccessoryReport::group($rows, 'style');

        return ApiResponse::ok(['statuses' => $statuses, 'all_statuses' => BudgetReport::STATUSES, 'options' => $this->budgetOptions($all), 'views' => $views,
            'matrix' => AccessoryReport::matrix($rows),
            'totals' => ['value' => round(array_sum(array_column($rows, 'value')), 2), 'order_qty' => round(array_sum(array_column($styleTotals, 'order_qty')), 2), 'style_value' => round(array_sum(array_column($styleTotals, 'style_value')), 2)]]);
    }

    public function accessoriesExport(Request $request): StreamedResponse
    {
        $this->allowEither('prebudget.view', 'prebudget.create');
        $this->allow('prebudget.export');
        $view = $this->pick($request, [...AccessoryReport::VIEWS, 'matrix'], 'style');
        [$budgets, , $statuses] = $this->counted($request);
        $rows = $budgets->flatMap(fn (PbBudget $b) => AccessoryReport::rows($b))->all();
        $title = __('prebudget.rp.acc_title').' — '.__("prebudget.rp.aview.{$view}");
        if ($view === 'matrix') {
            $m = AccessoryReport::matrix($rows);
            $data = array_map(fn ($r) => ['style' => $r['style'], 'budget_no' => $r['budget_no'], 'value' => $r['value']] + array_combine(array_map(fn ($i) => 'i:'.$i, $m['items']), array_map(fn ($i) => $r['cells'][$i] ?? null, $m['items'])), $m['rows']);
            $labels = array_combine(array_map(fn ($i) => 'i:'.$i, $m['items']), $m['items']);

            return $this->book('Accessories-Style-x-Item', $title, $this->countingLine($statuses), ['style', 'budget_no'], [...array_keys($labels), 'value'], $data, ['value' => round(array_sum(array_column($rows, 'value')), 2)], $labels);
        }
        $lead = match ($view) {
            'style' => ['style', 'budget_no', 'buyer', 'items', 'suppliers'],
            'item' => ['item', 'styles', 'suppliers'],
            'supplier' => ['supplier', 'items', 'styles'],
            default => ['buyer', 'styles', 'items'],
        };
        $figures = match ($view) {
            'style' => ['order_qty', 'style_value', 'value', 'cost_pc', 'acc_pct'],
            'buyer' => ['order_qty', 'style_value', 'value', 'acc_pct'],
            default => ['value'],
        };

        return $this->book('Accessories-'.$view, $title, $this->countingLine($statuses), $lead, $figures, AccessoryReport::group($rows, $view), ['value' => round(array_sum(array_column($rows, 'value')), 2)]);
    }

    /* ── Approval Report ───────────────────────────────────────────── */

    public function approval(Request $request): JsonResponse
    {
        $this->allowEither('prebudget.view', 'prebudget.create');
        [$rows, $steps, $all] = $this->approvalRows($request);

        return ApiResponse::ok(['steps' => $steps, 'rows' => $rows, 'options' => $this->budgetOptions(collect($all)->map(fn ($r) => (object) $r)),
            'summary' => $this->approvalSummary($rows), 'approvers' => $this->approverSummary($rows), 'months' => $this->approvalMonths($rows)]);
    }

    public function approvalExport(Request $request): StreamedResponse
    {
        $this->allowEither('prebudget.view', 'prebudget.create');
        $this->allow('prebudget.export');
        [$rows, $steps] = $this->approvalRows($request);
        $labels = [];
        $data = [];
        foreach ($steps as $i => $s) {
            $labels["step{$i}"] = $s;
        }
        foreach ($rows as $r) {
            $line = ['budget_no' => $r['budget_no'], 'buyer' => $r['buyer'], 'fob_value' => $r['fob_value'], 'sent_at' => $r['sent_at'], 'sent_by' => $r['sent_by'],
                'status' => __("prebudget.rp.astatus.{$r['status']}"), 'at_step' => $r['at_step'], 'returns' => $r['returns'], 'days' => $r['days'], 'done_at' => $r['done_at']];
            foreach ($r['steps'] as $i => $st) {
                $line["step{$i}"] = $st ? trim(($st['by'] ?? '').' '.($st['at'] ? substr($st['at'], 0, 10) : '')) : null;
            }
            $data[] = $line;
        }

        return $this->book('Approval-Report', __('prebudget.rp.approval_title'), '', ['budget_no', 'buyer', 'fob_value', 'sent_at', 'sent_by', 'status', 'at_step'], [...array_keys($labels), 'returns', 'days', 'done_at'], $data, [], $labels);
    }

    /* ── Monthly Summary ───────────────────────────────────────────── */

    public function monthly(Request $request): JsonResponse
    {
        $this->allowEither('prebudget.view', 'prebudget.create');
        $year = $this->year($request);
        [$months, $buyers, $totals] = $this->monthlyRows($year);
        $pending = $this->scoped()->where('status', PbBudget::PENDING)->with('requisitions')->get();
        $pendingFob = $pending->sum(fn (PbBudget $b) => OrderLink::countOnce($b->requisitions)->sum(fn ($r) => Formula::num($r->values['fob_value'] ?? null) ?? 0));
        $years = $this->scoped()->where('status', PbBudget::APPROVED)->whereNotNull('approved_at')->pluck('approved_at')
            ->map(fn ($d) => (int) CarbonImmutable::parse($d)->setTimezone('Asia/Dhaka')->format('Y'))->push((int) now('Asia/Dhaka')->format('Y'))->unique()->sortDesc()->values()->all();

        return ApiResponse::ok(['year' => $year, 'years' => $years, 'months' => $months, 'buyers' => $buyers, 'totals' => $totals,
            'pending' => ['budgets' => $pending->count(), 'fob_value' => round($pendingFob, 2)],
            'drafts' => $this->scoped()->whereIn('status', [PbBudget::DRAFT, PbBudget::RETURNED])->count()]);
    }

    public function monthlyExport(Request $request): StreamedResponse
    {
        $this->allowEither('prebudget.view', 'prebudget.create');
        $this->allow('prebudget.export');
        $year = $this->year($request);
        [$months, $buyers, $totals] = $this->monthlyRows($year);
        $figures = ['budgets', 'order_qty', 'fob_value', 'total_cost', 'cm', 'cm_pct', 'utilities', 'utilities_pct', 'cm_utilities', 'cm_utilities_pct'];
        $by = $request->query('view') === 'buyer';

        return $this->book('Monthly-Summary-'.$year.($by ? '-by-buyer' : ''), __('prebudget.rp.monthly_title').' — '.$year, $this->countingLine([PbBudget::APPROVED]),
            [$by ? 'buyer' : 'month'], $figures, $by ? $buyers : $months, $totals);
    }

    /* ── Audit Log (admins only) ───────────────────────────────────── */

    public function audit(Request $request): JsonResponse
    {
        $this->allow('prebudget.master.manage');
        [$page, $meta, $users] = $this->auditPage($request, 50);

        return ApiResponse::ok(['rows' => $page, 'meta' => $meta, 'users' => $users,
            'kinds' => PbChange::query()->select('kind')->distinct()->orderBy('kind')->pluck('kind')->all()]);
    }

    public function auditExport(Request $request): StreamedResponse
    {
        $this->allow('prebudget.master.manage');
        $this->allow('prebudget.export');
        [$page] = $this->auditPage($request, 5000);
        $rows = array_map(fn ($r) => ['subject' => __("prebudget.rp.subject.{$r['subject']}"), 'summary' => implode('; ', array_map(fn ($c) => $c['column'] ? "{$c['column']}: ".($c['old'] ?? '—').' → '.($c['new'] ?? '—') : '', $r['changes']))] + $r, $page);

        return $this->book('Pre-Budget-Audit-Log', __('prebudget.rp.audit_title'), '', ['at', 'subject', 'kind', 'ref', 'summary', 'user'], [], $rows, []);
    }

    /* ── Shared ────────────────────────────────────────────────────── */

    /**
     * The budgets counted: reached, with the asked statuses (Approved by
     * default) and dates, then cut to the asked buyer / budget. Also the ones
     * before that cut (for the filter lists).
     *
     * @return array{0: Collection<int, PbBudget>, 1: Collection<int, PbBudget>, 2: list<string>}
     */
    private function counted(Request $request): array
    {
        $q = $request->validate([
            'status' => ['nullable', 'array'], 'status.*' => [Rule::in(BudgetReport::STATUSES)],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
            'buyer' => ['nullable', 'string', 'max:255'], 'budget_no' => ['nullable', 'string', 'max:60'],
        ]);
        $statuses = array_values(array_unique($q['status'] ?? [])) ?: [PbBudget::APPROVED];
        $all = $this->scoped()->whereIn('status', $statuses)->orderBy('budget_no')->limit(1000)->get()
            ->filter(function (PbBudget $b) use ($q): bool {
                $date = BudgetReport::dateOf($b);

                return (empty($q['from']) || $date >= $q['from']) && (empty($q['to']) || $date <= $q['to']);
            })->values();
        $budgets = $all->filter(fn (PbBudget $b) => (empty($q['buyer']) || $b->buyer_name === $q['buyer']) && (empty($q['budget_no']) || $b->label() === $q['budget_no']))->values();

        return [$budgets, $all, $statuses];
    }

    /** @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: list<string>} */
    private function budgetRows(Request $request): array
    {
        $q = $request->validate(array_fill_keys(self::FILTERS, ['nullable', 'string', 'max:255']));
        $sub = Request::create('/', 'GET', ['status' => $request->input('status'), 'from' => $request->input('from'), 'to' => $request->input('to')]);
        [, $budgets, $statuses] = $this->counted($sub);
        $factories = $this->factories();
        $all = $budgets->flatMap(fn (PbBudget $b) => BudgetReport::rows($b, $factories))->all();
        $rows = array_values(array_filter($all, function (array $r) use ($q): bool {
            foreach (self::FILTERS as $f) {
                if (! empty($q[$f]) && (string) ($r[$f] ?? '') !== $q[$f]) {
                    return false;
                }
            }

            return true;
        }));

        return [$rows, $all, $statuses];
    }

    /** @param  Collection<int, PbBudget>  $budgets  @return list<array<string, mixed>> */
    private function yarnRows(Collection $budgets): array
    {
        $sheet = new BudgetSheet;

        return $budgets->flatMap(fn (PbBudget $b) => YarnReport::rows($b, $sheet->view($b)))->all();
    }

    /** @param  Collection<int, PbBudget>  $budgets  @return list<array<string, mixed>> */
    private function purchaseRows(Collection $budgets, string $kind): array
    {
        $sheet = new BudgetSheet;
        $users = DB::table('users')->whereIn('id', $budgets->pluck('updated_by')->filter()->unique())->pluck('name', 'id');

        return $budgets->flatMap(fn (PbBudget $b) => YarnReport::purchases($b, $sheet->view($b), $kind, $users))->values()->all();
    }

    /**
     * Every approval round of the budgets reached (each Finalize is one): its
     * budget, when and by whom it was sent, where it is, each step's signer
     * and date, how often it came back and how many days it took.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<string>, 2: list<array<string, mixed>>}
     */
    private function approvalRows(Request $request): array
    {
        $q = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'buyer' => ['nullable', 'string', 'max:255'], 'budget_no' => ['nullable', 'string', 'max:60']]);
        $w = BudgetApproval::workflow($this->caller()->companyId);
        $steps = $w ? BudgetApproval::steps($w)->pluck('name')->values()->all() : [];
        $budgets = $this->scoped()->with('requisitions')->get()->keyBy('id');
        $requests = DB::table('approval_requests')->where('company_id', $this->caller()->companyId)->where('entity_type', 'PRE_BUDGET')
            ->whereIn('entity_id', $budgets->keys())->orderByDesc('requested_at')->limit(2000)->get();
        $actions = DB::table('approval_actions')->whereIn('approval_request_id', $requests->pluck('id'))->orderBy('acted_at')->get()->groupBy('approval_request_id');
        $users = DB::table('users')->whereIn('id', $requests->pluck('requested_by')->merge($actions->flatten()->pluck('approver_id'))->filter()->unique())->pluck('name', 'id');
        $tz = 'Asia/Dhaka';
        $iso = fn ($d) => $d ? CarbonImmutable::parse($d)->toIso8601String() : null;

        $all = [];
        foreach ($requests as $req) {
            $b = $budgets->get($req->entity_id);
            if ($b === null) {
                continue;
            }
            $acts = $actions->get($req->id) ?? collect();
            $byStep = array_fill(0, count($steps), null);
            $prev = CarbonImmutable::parse($req->requested_at);
            $timeline = [];
            foreach ($acts as $a) {
                $at = CarbonImmutable::parse($a->acted_at);
                if (in_array($a->action, ['APPROVED', 'RETURNED', 'REJECTED'], true)) {
                    $timeline[] = ['by' => $users[$a->approver_id] ?? null, 'action' => $a->action, 'hours' => round($prev->diffInMinutes($at) / 60, 1)];
                }
                if ($a->action === 'APPROVED' && $a->step >= 1 && $a->step <= count($steps)) {
                    $byStep[$a->step - 1] = ['by' => $users[$a->approver_id] ?? null, 'at' => $at->toIso8601String()];
                }
                $prev = $at;
            }
            $done = $req->completed_at ? CarbonImmutable::parse($req->completed_at) : null;
            $sent = CarbonImmutable::parse($req->requested_at);
            $fob = OrderLink::countOnce($b->requisitions)->sum(fn ($r) => Formula::num($r->values['fob_value'] ?? null) ?? 0);
            $all[] = [
                'budget_no' => $b->label(), 'buyer' => $b->buyer_name, 'fob_value' => round($fob, 2),
                'sent_at' => $sent->toIso8601String(), 'sent_date' => $sent->setTimezone($tz)->toDateString(), 'sent_by' => $users[$req->requested_by] ?? null,
                'status' => $req->status, 'at_step' => $req->status === 'PENDING' ? ($steps[max(0, (int) $req->current_step - 1)] ?? null) : null,
                'steps' => $byStep, 'returns' => $acts->where('action', 'RETURNED')->count(), 'done_at' => $iso($req->completed_at),
                'days' => round($sent->diffInMinutes($done ?? CarbonImmutable::now()) / 1440, 1), 'timeline' => $timeline,
            ];
        }
        $rows = array_values(array_filter($all, fn ($r) => (empty($q['from']) || $r['sent_date'] >= $q['from']) && (empty($q['to']) || $r['sent_date'] <= $q['to'])
            && (empty($q['buyer']) || $r['buyer'] === $q['buyer']) && (empty($q['budget_no']) || $r['budget_no'] === $q['budget_no'])));

        return [$rows, $steps, $all];
    }

    /** @param  list<array<string, mixed>>  $rows  @return array<string, mixed> */
    private function approvalSummary(array $rows): array
    {
        $approved = array_filter($rows, fn ($r) => $r['status'] === 'APPROVED');

        return [
            'sent' => count($rows), 'approved' => count($approved), 'pending' => count(array_filter($rows, fn ($r) => $r['status'] === 'PENDING')),
            'returned' => count(array_filter($rows, fn ($r) => in_array($r['status'], ['RETURNED', 'REJECTED'], true))),
            'returns' => array_sum(array_column($rows, 'returns')),
            'avg_days' => $approved === [] ? null : round(array_sum(array_column($approved, 'days')) / count($approved), 1),
        ];
    }

    /** Each signer: how many they approved and sent back, and how long they took on average. @return list<array<string, mixed>> */
    private function approverSummary(array $rows): array
    {
        $by = [];
        foreach ($rows as $r) {
            foreach ($r['timeline'] as $t) {
                $k = $t['by'] ?? '—';
                $by[$k] ??= ['approver' => $k, 'approved' => 0, 'returned' => 0, 'rejected' => 0, 'hours' => []];
                $by[$k][strtolower($t['action'])]++;
                $by[$k]['hours'][] = $t['hours'];
            }
        }

        return array_values(array_map(fn ($a) => ['approver' => $a['approver'], 'approved' => $a['approved'], 'returned' => $a['returned'], 'rejected' => $a['rejected'],
            'avg_hours' => $a['hours'] === [] ? null : round(array_sum($a['hours']) / count($a['hours']), 1)], $by));
    }

    /** Sent and approved, month by month. @return list<array<string, mixed>> */
    private function approvalMonths(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $m = substr($r['sent_date'], 0, 7);
            $out[$m] ??= ['month' => $m, 'sent' => 0, 'approved' => 0, 'returned' => 0];
            $out[$m]['sent']++;
            if ($r['status'] === 'APPROVED') {
                $out[$m]['approved']++;
            } elseif (in_array($r['status'], ['RETURNED', 'REJECTED'], true)) {
                $out[$m]['returned']++;
            }
        }
        krsort($out);

        return array_values($out);
    }

    /**
     * The approved budgets of a year by month of approval and by buyer: their
     * quantities, FOB, Total Cost, CM, All Utilities and the shares.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: array<string, mixed>}
     */
    private function monthlyRows(int $year): array
    {
        $factories = $this->factories();
        $rows = [];
        foreach ($this->scoped()->where('status', PbBudget::APPROVED)->whereNotNull('approved_at')->get() as $b) {
            $date = BudgetReport::dateOf($b);
            if ($date === null || (int) substr($date, 0, 4) !== $year) {
                continue;
            }
            foreach (BudgetReport::rows($b, $factories) as $r) {
                $rows[] = $r + ['month' => substr($date, 0, 7)];
            }
        }
        $sum = function (array $g, array $base): array {
            $row = $base + ['budgets' => count(array_unique(array_column($g, 'budget_no')))];
            foreach (['order_qty', 'fob_value', 'net_fob', 'total_cost', 'cm', 'utilities', 'cm_utilities'] as $f) {
                $row[$f] = round(array_sum(array_column($g, $f)), 2);
            }
            foreach (BudgetReport::PERCENTS as $pct => $of) {
                $row[$pct] = $row['net_fob'] > 0 ? round($row[$of] / $row['net_fob'] * 100, 2) : null;
            }

            return $row;
        };
        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $key = sprintf('%04d-%02d', $year, $m);
            $months[] = $sum(array_values(array_filter($rows, fn ($r) => $r['month'] === $key)), ['month' => $key]);
        }
        $byBuyer = [];
        foreach ($rows as $r) {
            $byBuyer[$r['buyer'] ?? '—'][] = $r;
        }
        $buyers = [];
        foreach ($byBuyer as $name => $g) {
            $buyers[] = $sum($g, ['buyer' => $name]);
        }
        usort($buyers, fn ($a, $b) => $b['fob_value'] <=> $a['fob_value']);

        return [$months, $buyers, $sum($rows, [])];
    }

    /**
     * A page of the audit trail, one entry per save (batch): when, what (a
     * requisition or a budget), the action, its number, the changed fields and who.
     *
     * @return array{0: list<array<string, mixed>>, 1: array<string, int>, 2: list<string>}
     */
    private function auditPage(Request $request, int $per): array
    {
        $q = $request->validate([
            'subject' => ['nullable', Rule::in(['BUDGET', 'REQUISITION'])], 'kind' => ['nullable', 'string', 'max:40'], 'user' => ['nullable', 'string', 'max:255'],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $userIds = ! empty($q['user']) ? DB::table('users')->where('name', $q['user'])->pluck('id') : null;
        $base = PbChange::query()
            ->when($q['subject'] ?? null, fn ($w, $v) => $w->where('subject', $v))
            ->when($q['kind'] ?? null, fn ($w, $v) => $w->where('kind', $v))
            ->when($userIds, fn ($w) => $w->whereIn('changed_by', $userIds))
            ->when($q['from'] ?? null, fn ($w, $v) => $w->where('changed_at', '>=', CarbonImmutable::parse($v, 'Asia/Dhaka')->startOfDay()->utc()))
            ->when($q['to'] ?? null, fn ($w, $v) => $w->where('changed_at', '<=', CarbonImmutable::parse($v, 'Asia/Dhaka')->endOfDay()->utc()));
        $batches = (clone $base)->select('batch', DB::raw('max(changed_at) as at'))->groupBy('batch')->orderByDesc('at');
        $total = DB::query()->fromSub((clone $batches), 'b')->count();
        $page = max(1, (int) ($q['page'] ?? 1));
        $ids = (clone $batches)->forPage($page, $per)->pluck('batch');
        $changes = (clone $base)->whereIn('batch', $ids)->get()->groupBy('batch');
        $budgetNos = PbBudget::query()->whereIn('id', $changes->flatten()->where('subject', 'BUDGET')->pluck('subject_id')->unique())->get()->mapWithKeys(fn (PbBudget $b) => [$b->id => $b->label()]);
        $serials = DB::table('pb_requisitions')->whereIn('id', $changes->flatten()->where('subject', 'REQUISITION')->pluck('subject_id')->unique())->pluck('serial_no', 'id');
        $users = DB::table('users')->whereIn('id', $changes->flatten()->pluck('changed_by')->filter()->unique())->pluck('name', 'id');

        $rows = [];
        foreach ($ids as $batch) {
            $g = $changes->get($batch) ?? collect();
            $first = $g->first();
            if ($first === null) {
                continue;
            }
            $subjects = $g->pluck('subject_id')->unique();
            $refs = $subjects->map(fn ($id) => $first->subject === 'BUDGET' ? ($budgetNos[$id] ?? null) : (isset($serials[$id]) ? '#'.$serials[$id] : null))->filter()->values();
            $rows[] = [
                'batch' => $batch, 'at' => CarbonImmutable::parse($g->max('changed_at'))->toIso8601String(), 'subject' => $first->subject, 'kind' => $first->kind,
                'ref' => $refs->take(5)->implode(', ').($refs->count() > 5 ? ' +'.($refs->count() - 5) : ''), 'records' => $subjects->count(),
                'changes' => $g->filter(fn ($c) => $c->column_key !== null)->take(12)->map(fn ($c) => ['column' => $c->column_key, 'old' => $c->old_value, 'new' => $c->new_value])->values()->all(),
                'more' => max(0, $g->whereNotNull('column_key')->count() - 12), 'user' => $users[$first->changed_by] ?? null,
            ];
        }
        $names = DB::table('users')->whereIn('id', PbChange::query()->select('changed_by')->distinct()->pluck('changed_by')->filter())->orderBy('name')->pluck('name')->all();

        return [$rows, ['page' => $page, 'per_page' => $per, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $per))], $names];
    }

    /** @param  list<array<string, mixed>>  $rows  @param  list<string>  $keys  @return array<string, list<string>> */
    private function options(array $rows, array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = collect($rows)->pluck($k)->filter()->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
        }

        return $out;
    }

    /** @return array{buyer: list<string>, budget_no: list<string>} */
    private function budgetOptions(Collection $budgets): array
    {
        return [
            'buyer' => $budgets->map(fn ($b) => $b->buyer_name ?? $b->buyer ?? null)->filter()->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all(),
            'budget_no' => $budgets->map(fn ($b) => $b instanceof PbBudget ? $b->label() : ($b->budget_no ?? null))->filter()->unique()->sort(SORT_NATURAL)->values()->all(),
        ];
    }

    private function factories(): Collection
    {
        return DB::table('factories')->where('company_id', $this->caller()->companyId)->pluck('name', 'code');
    }

    private function pick(Request $request, array $allowed, string $default): string
    {
        $v = $request->query('view');

        return in_array($v, $allowed, true) ? $v : $default;
    }

    private function year(Request $request): int
    {
        $y = (int) $request->query('year', now('Asia/Dhaka')->format('Y'));

        return $y >= 2000 && $y <= 2100 ? $y : (int) now('Asia/Dhaka')->format('Y');
    }

    private function countingLine(array $statuses): string
    {
        return __('prebudget.rp.counting', ['statuses' => implode(', ', array_map(fn ($s) => __("prebudget.budget.status.{$s}"), $statuses))]);
    }

    /**
     * An Excel book of one table: the title, a line under it, the header in the
     * report's dark blue, the rows, and the totals (for the figures given).
     *
     * @param  list<string>  $lead  text columns  @param  list<string>  $figures  number columns
     * @param  list<array<string, mixed>>  $rows  @param  array<string, mixed>  $totals
     * @param  array<string, string>  $labels  a column's own heading (else prebudget.rp.c.<key>)
     */
    private function book(string $file, string $title, string $sub, array $lead, array $figures, array $rows, array $totals, array $labels = []): StreamedResponse
    {
        $cols = array_merge($lead, $figures);
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle(mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', ' ', $title), 0, 31));
        $last = Coordinate::stringFromColumnIndex(max(1, count($cols)));
        $sheet->setCellValue('A1', $title);
        $sheet->mergeCells("A1:{$last}1");
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        if ($sub !== '') {
            $sheet->setCellValue('A2', $sub);
            $sheet->mergeCells("A2:{$last}2");
        }
        foreach ($cols as $i => $c) {
            $sheet->setCellValue([$i + 1, 4], $labels[$c] ?? __("prebudget.rp.c.{$c}"));
        }
        $head = $sheet->getStyle("A4:{$last}4");
        $head->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $head->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF1E3A5F');
        $head->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
        $r = 5;
        foreach ($rows as $row) {
            foreach ($cols as $i => $c) {
                $v = $row[$c] ?? null;
                if ($c === 'status' && is_string($v) && $v !== '' && ! str_contains($v, ' ')) {
                    $v = implode(', ', array_map(fn ($s) => __("prebudget.budget.status.{$s}"), explode(', ', $v)));
                }
                $sheet->setCellValue([$i + 1, $r], is_array($v) ? implode(', ', $v) : $v);
            }
            $r++;
        }
        if ($totals !== []) {
            $sheet->setCellValue([1, $r], __('prebudget.rp.total'));
            foreach ($figures as $i => $f) {
                if (array_key_exists($f, $totals)) {
                    $sheet->setCellValue([count($lead) + $i + 1, $r], $totals[$f]);
                }
            }
            $sheet->getStyle("A{$r}:{$last}{$r}")->getFont()->setBold(true);
        }
        foreach ($cols as $i => $c) {
            $col = Coordinate::stringFromColumnIndex($i + 1);
            if (in_array($c, $figures, true)) {
                $fmt = in_array($c, self::QTY, true) ? '#,##0' : (str_ends_with($c, '_pct') ? '0.00"%"' : (in_array($c, ['action', 'updated_at', 'by', 'done_at'], true) || str_starts_with($c, 'step') ? null : '#,##0.00'));
                if ($fmt) {
                    $sheet->getStyle("{$col}5:{$col}{$r}")->getNumberFormat()->setFormatCode($fmt);
                }
                $sheet->getColumnDimension($col)->setWidth(str_starts_with($c, 'step') ? 24 : 13);
            } else {
                $sheet->getColumnDimension($col)->setWidth(in_array($c, ['budgets', 'styles', 'items', 'suppliers', 'unit', 'date', 'status', 'type'], true) ? 11 : ($c === 'summary' ? 70 : 22));
            }
        }
        $sheet->freezePane('A5');

        return response()->streamDownload(fn () => (new Xlsx($book))->save('php://output'), $file.'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
