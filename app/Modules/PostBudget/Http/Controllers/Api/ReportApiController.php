<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Http\Controllers\Api;

use App\Modules\PostBudget\Http\Controllers\Api\Concerns\FindsBudgets;
use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PostBudget\Support\Heads;
use App\Modules\PostBudget\Support\PrePostCompare;
use App\Shared\Pdf\TablePdf;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Post-Budget → reports (AnnotechERP 41, step 4): Pending Issue — every
 * budget line still to issue (or issued over its budget), by contract, head,
 * supplier or buyer — and the Dashboard's cards over the open budgets. The
 * Contract Ledger is the Issue page's contract view, read only. Pre vs Post
 * (step 5, user 2026-12-07): each head's Pre | Post | Issued, by budget,
 * contract, buyer or job, a budget's heads, jobs and accessory items, and
 * the same as Excel or PDF.
 */
class ReportApiController extends ApiController
{
    use FindsBudgets;

    private function reach(): Builder
    {
        return $this->caller()->can('postbudget.issue') ? PsbBudget::query() : $this->scoped();
    }

    /** Lines of the open budgets with what is issued, each as a row (the base of both reports). */
    private function lineRows(): \Illuminate\Support\Collection
    {
        $issued = DB::table('psb_issue_lines as x')->join('psb_issues as i', 'i.id', '=', 'x.issue_id')->whereNull('i.cancelled_at')
            ->groupBy('x.budget_line_id')->selectRaw('x.budget_line_id, sum(x.usd) as usd');

        return DB::table('psb_budget_lines as l')->where('l.company_id', $this->caller()->companyId)
            ->join('psb_budgets as b', 'b.id', '=', 'l.budget_id')->join('psb_budget_jobs as j', 'j.id', '=', 'l.budget_job_id')
            ->whereIn('b.id', $this->reach()->where('status', PsbBudget::OPEN)->select('id'))
            ->leftJoinSub($issued, 'iss', 'iss.budget_line_id', '=', 'l.id')->leftJoin('mp_suppliers as s', 's.id', '=', 'l.supplier_id')
            ->select(['l.id', 'l.head', 'l.item_name', 'l.usd', 'l.info', 'b.budget_no', 'b.revision_no', 'b.contract_no', 'b.buyer_name', 'b.budget_date', 'j.job_no', 'j.style', 's.name as supplier', DB::raw('coalesce(iss.usd, 0) as issued')])
            ->orderBy('b.contract_no')->orderBy('b.budget_seq')->orderBy('j.sort_order')->orderBy('l.sort_order')->get()
            ->map(function ($r) {
                $info = json_decode((string) ($r->info ?? 'null'), true) ?: [];

                return [
                    'id' => $r->id, 'contract_no' => $r->contract_no, 'buyer' => $r->buyer_name, 'budget_no' => $r->budget_no.($r->revision_no ? "-R{$r->revision_no}" : ''),
                    'date' => substr((string) $r->budget_date, 0, 10), 'job_no' => $r->job_no, 'style' => $r->style, 'head' => $r->head, 'item' => $r->item_name,
                    'supplier' => $r->supplier ?? ($info['supplier_name'] ?? null), 'usd' => round((float) $r->usd, 2), 'issued' => round((float) $r->issued, 2),
                    'balance' => round((float) $r->usd - (float) $r->issued, 2),
                ];
            })
            // Yarn / Woven Fabric are issued by contract (user, 2026-12-07): one row per contract, its jobs listed.
            ->groupBy(fn ($r) => in_array($r['head'], Heads::BY_CONTRACT, true) ? 'POOL|'.mb_strtoupper($r['contract_no']).'|'.$r['head'] : $r['id'])
            ->map(function ($g) {
                $r = $g->first();
                if (! in_array($r['head'], Heads::BY_CONTRACT, true)) {
                    return $r;
                }
                $usd = round($g->sum('usd'), 2);
                $issued = round($g->sum('issued'), 2);
                $sup = $g->pluck('supplier')->filter()->unique();

                return ['job_no' => $g->pluck('job_no')->unique()->implode(', '), 'style' => $g->pluck('style')->filter()->unique()->implode(', ') ?: null,
                    'budget_no' => $g->pluck('budget_no')->unique()->implode(', '), 'supplier' => $sup->count() === 1 ? $sup->first() : null,
                    'usd' => $usd, 'issued' => $issued, 'balance' => round($usd - $issued, 2), 'jobs' => $g->pluck('job_no')->unique()->values()->all()] + $r;
            })->values();
    }

    /** Pending Issue: the lines with a balance (or, `over`, issued beyond the budget). */
    public function pending(Request $request): JsonResponse
    {
        $this->allowEither('postbudget.view', 'postbudget.issue');
        $f = $request->validate(['head' => ['nullable', Rule::in(Heads::ALL)], 'show' => ['nullable', Rule::in(['pending', 'over', 'all'])], 'q' => ['nullable', 'string', 'max:120']]);
        $show = $f['show'] ?? 'pending';
        $needle = mb_strtolower(trim((string) ($f['q'] ?? '')));
        $rows = $this->lineRows()
            ->filter(fn ($r) => match ($show) { 'pending' => $r['balance'] >= 0.005, 'over' => $r['balance'] <= -0.005, default => true })
            ->filter(fn ($r) => empty($f['head']) || $r['head'] === $f['head'])
            ->filter(fn ($r) => $needle === '' || str_contains(mb_strtolower(implode(' ', [$r['contract_no'], $r['buyer'], $r['job_no'], $r['item'], $r['supplier'], $r['budget_no']])), $needle))
            ->values();

        return ApiResponse::ok(['rows' => $rows->take(5000)->all(), 'count' => $rows->count()]);
    }

    /** Dashboard: the open budgets' value, cost, MATCHED, issued and balance, the heads and the contracts most still to issue. */
    public function dashboard(): JsonResponse
    {
        $this->allowEither('postbudget.view', 'postbudget.issue');
        $budgets = $this->reach()->where('status', PsbBudget::OPEN)->get(['id', 'contract_no', 'buyer_name', 'values']);
        $lines = $this->lineRows();
        $v = fn ($b, $k) => (float) (($b->values ?? [])[$k] ?? 0);
        $value = $budgets->sum(fn ($b) => $v($b, 'value'));
        // Total Cost has CM in it (user, 2026-12-07).
        $cost = $budgets->sum(fn ($b) => $v($b, 'total_cost'));
        $notMatched = $budgets->filter(fn ($b) => ! Heads::matched($v($b, 'value'), $v($b, 'total_cost')))->count();
        $heads = collect(Heads::ALL)->map(fn ($h) => [
            'head' => $h, 'usd' => round($lines->where('head', $h)->sum('usd'), 2), 'issued' => round($lines->where('head', $h)->sum('issued'), 2),
        ])->map(fn ($h) => $h + ['balance' => round($h['usd'] - $h['issued'], 2)])->values()->all();
        $contracts = $lines->groupBy(fn ($r) => mb_strtoupper($r['contract_no']))->map(fn ($g) => [
            'contract_no' => $g->first()['contract_no'], 'buyer' => $g->first()['buyer'], 'usd' => round($g->sum('usd'), 2), 'issued' => round($g->sum('issued'), 2),
            'balance' => round($g->sum('usd') - $g->sum('issued'), 2), 'over' => $g->where('balance', '<=', -0.005)->count(),
        ])->sortByDesc('balance')->take(10)->values()->all();

        // Pre vs Post (step 5): the open budgets made from a pre-budget, every head added up three ways.
        $withPre = PrePostCompare::budgets($this->reach()->where('status', PsbBudget::OPEN)->whereNotNull('pre_snapshot')->with('jobs.lines')->get());
        $cmp = PrePostCompare::total($withPre)['h'][PrePostCompare::TOTAL];

        return ApiResponse::ok([
            // Step 7: approved pre-budgets still without a post-budget.
            'awaiting' => count(\App\Modules\PostBudget\Support\PreBudgetSource::awaiting($this->buyerScope())),
            'compare' => ['budgets' => count($withPre), 'pre' => $cmp['pre'], 'post' => $cmp['post'], 'issued' => $cmp['issued'], 'diff_pct' => PrePostCompare::diffPct($cmp['pre'], $cmp['post'])],
            'budgets' => $budgets->count(), 'contracts' => $budgets->pluck('contract_no')->map(fn ($c) => mb_strtoupper($c))->unique()->count(),
            'value' => round($value, 2), 'cost' => round($cost, 2), 'cost_pct' => $value > 0 ? round($cost / $value * 100, 2) : null,
            'not_matched' => $notMatched, 'usd' => round($lines->sum('usd'), 2), 'issued' => round($lines->sum('issued'), 2),
            'balance' => round($lines->sum('usd') - $lines->sum('issued'), 2), 'over_lines' => $lines->where('balance', '<=', -0.005)->count(),
            'over_usd' => round(-$lines->where('balance', '<=', -0.005)->sum('balance'), 2),
            'heads' => $heads, 'top' => $contracts,
        ]);
    }

    /* ── Pre vs Post vs Issued (step 5) ───────────────────────────── */

    /** The report: rows by view with their total, and the buyers to filter by. */
    public function compare(Request $request): JsonResponse
    {
        $this->allowEither('postbudget.view', 'postbudget.issue');
        [$f, $budgets] = $this->compareBudgets($request);
        $rows = PrePostCompare::rows(PrePostCompare::budgets($budgets), $f['view']);

        return ApiResponse::ok([
            'view' => $f['view'], 'rows' => $rows, 'total' => PrePostCompare::total($rows),
            'buyers' => $this->reach()->whereIn('status', [PsbBudget::OPEN, PsbBudget::CLOSED])->distinct()->orderBy('buyer_name')->pluck('buyer_name')->filter()->values()->all(),
        ]);
    }

    /** One budget: its heads, jobs and accessory items, each three ways. */
    public function compareBudget(string $no): JsonResponse
    {
        $this->allowEither('postbudget.view', 'postbudget.issue');
        $rev = 0;
        if (preg_match('/^(.*)-R(\d+)$/', $no, $m)) {
            [$no, $rev] = [$m[1], (int) $m[2]];
        }
        $b = $this->reach()->where('budget_no', $no)->where('revision_no', $rev)->with('jobs.lines')->first() ?? abort(404);

        return ApiResponse::ok(PrePostCompare::budgets(collect([$b]))[0]);
    }

    /** The report as Excel: each head Pre | Post | Issued | Post − Pre | % | Issued − Post. */
    public function compareExcel(Request $request): StreamedResponse
    {
        $this->allowEither('postbudget.view', 'postbudget.issue');
        [$columns, $rows, $total, $f] = $this->compareTable($request);

        return response()->streamDownload(function () use ($columns, $rows, $total): void {
            $writer = new Writer;
            $writer->openToFile('php://output');
            $writer->addRow(Row::fromValues(array_column($columns, 'label')));
            foreach ([...$rows, $total] as $r) {
                $writer->addRow(Row::fromValues(array_map(fn ($v) => $v ?? '', $r)));
            }
            $writer->close();
        }, 'pre-vs-post-'.$f['view'].'-'.now()->format('Ymd-His').'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /** The report as a PDF (TablePdf), opened in the browser to print or save. */
    public function comparePdf(Request $request): Response
    {
        $this->allowEither('postbudget.view', 'postbudget.issue');
        [$columns, $rows, $total, $f] = $this->compareTable($request);
        $meta = array_filter([
            __('postbudget.cmp.view') => __("postbudget.cmp.views.{$f['view']}"), __('postbudget.cmp.head') => $f['head'] === 'ALL' ? __('postbudget.cmp.all_heads') : __('postbudget.cmp.heads.'.$f['head']),
            __('postbudget.cmp.from') => $f['from'] ?? null, __('postbudget.cmp.to') => $f['to'] ?? null, __('postbudget.f.buyer') => $f['buyer'] ?? null,
        ]);
        $body = (new TablePdf(__('postbudget.screens.compare'), array_map(fn ($c) => ['label' => $c['label'], 'numeric' => $c['numeric']], $columns), $rows, $meta, $total))->output();

        return response($body, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="pre-vs-post.pdf"']);
    }

    /** @return array{0: array<string, mixed>, 1: \Illuminate\Support\Collection<int, PsbBudget>} */
    private function compareBudgets(Request $request): array
    {
        $f = $request->validate([
            'view' => ['nullable', Rule::in(PrePostCompare::VIEWS)], 'head' => ['nullable', Rule::in([...PrePostCompare::HEADS, 'ALL'])],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'buyer' => ['nullable', 'string', 'max:120'],
            'q' => ['nullable', 'string', 'max:120'], 'pre' => ['nullable', Rule::in(['all', 'with', 'without'])],
        ]);
        $f['view'] ??= 'budget';
        $f['head'] ??= PrePostCompare::TOTAL;
        $needle = mb_strtoupper(trim((string) ($f['q'] ?? '')));
        $budgets = $this->reach()->whereIn('status', [PsbBudget::OPEN, PsbBudget::CLOSED])
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('budget_date', '>=', $v))->when($f['to'] ?? null, fn ($q, $v) => $q->where('budget_date', '<=', $v))
            ->when($f['buyer'] ?? null, fn ($q, $v) => $q->where('buyer_name', $v))
            ->when(($f['pre'] ?? 'all') === 'with', fn ($q) => $q->whereNotNull('pre_snapshot'))->when(($f['pre'] ?? 'all') === 'without', fn ($q) => $q->whereNull('pre_snapshot'))
            ->when($needle !== '', fn ($q) => $q->where(fn ($w) => $w->whereRaw('upper(contract_no) like ?', ["%{$needle}%"])->orWhereRaw('upper(budget_no) like ?', ["%{$needle}%"])
                ->orWhereRaw('upper(coalesce(pre_budget_no, \'\')) like ?', ["%{$needle}%"])->orWhereHas('jobs', fn ($j) => $j->whereRaw('upper(job_no) like ?', ["%{$needle}%"])->orWhereRaw('upper(coalesce(style, \'\')) like ?', ["%{$needle}%"]))))
            ->with('jobs.lines')->orderByDesc('budget_date')->orderByDesc('budget_seq')->limit(1000)->get();

        return [$f, $budgets];
    }

    /**
     * The report as a table for Excel / PDF: the lead columns by view, then
     * one head six ways (or every head three ways), and the total row.
     *
     * @return array{0: list<array{label: string, numeric: bool}>, 1: list<list<mixed>>, 2: list<mixed>, 3: array<string, mixed>}
     */
    private function compareTable(Request $request): array
    {
        [$f, $budgets] = $this->compareBudgets($request);
        $rows = PrePostCompare::rows(PrePostCompare::budgets($budgets), $f['view']);
        $lead = match ($f['view']) {
            'budget' => ['budget_no', 'pre_budget_no', 'contract_no', 'buyer', 'budget_date'],
            'job' => ['budget_no', 'contract_no', 'job_no', 'style'],
            'contract' => ['contract_no', 'buyer', 'budgets'],
            default => ['buyer', 'budgets'],
        };
        $heads = $f['head'] === 'ALL' ? PrePostCompare::HEADS : [$f['head']];
        $cols = array_map(fn ($k) => ['label' => __("postbudget.cmp.cols.{$k}"), 'numeric' => $k === 'budgets'], $lead);
        $cols[] = ['label' => __('postbudget.cmp.cols.value_pre'), 'numeric' => true];
        $cols[] = ['label' => __('postbudget.cmp.cols.value_post'), 'numeric' => true];
        $six = count($heads) === 1;
        foreach ($heads as $h) {
            $name = __("postbudget.cmp.heads.{$h}");
            foreach ($six ? ['pre', 'post', 'issued', 'diff', 'diff_pct', 'over'] : ['pre', 'post', 'issued'] as $w) {
                $cols[] = ['label' => "{$name} · ".__("postbudget.cmp.cols.{$w}"), 'numeric' => true];
            }
        }
        $cells = function (array $r, bool $isTotal = false) use ($lead, $heads, $six): array {
            $out = [];
            foreach ($lead as $i => $k) {
                $v = $r[$k] ?? null;
                $out[] = $isTotal ? ($i === 0 ? __('postbudget.cmp.total') : null) : (is_bool($v) ? null : $v);
            }
            $out[] = $r['value_pre'];
            $out[] = $r['value_post'];
            foreach ($heads as $h) {
                $x = $r['h'][$h];
                $out[] = $x['pre'];
                $out[] = $x['post'];
                $out[] = $x['issued'];
                if ($six) {
                    // Post − Pre over the budgets with a pre-budget only (the total row's `base`; a row is one or the other).
                    $d = $isTotal ? $r['base'][$h] : ($r['has_pre'] ?? false ? $x : null);
                    $out[] = $d ? round($d['post'] - $d['pre'], 2) : null;
                    $out[] = $d ? PrePostCompare::diffPct($d['pre'], $d['post']) : null;
                    $out[] = round($x['issued'] - $x['post'], 2);
                }
            }

            return $out;
        };

        return [$cols, array_map(fn ($r) => $cells($r), $rows), $cells(PrePostCompare::total($rows), true), $f];
    }
}
