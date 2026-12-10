<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Http\Controllers\Api;

use App\Modules\MaterialProcurement\Models\MaterialSupplier;
use App\Modules\PostBudget\Http\Controllers\Api\Concerns\FindsBudgets;
use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PostBudget\Models\PsbBudgetLine;
use App\Modules\PostBudget\Models\PsbIssue;
use App\Modules\PostBudget\Models\PsbIssueLine;
use App\Modules\PostBudget\Support\AccSheet;
use App\Modules\PostBudget\Support\ContractPool;
use App\Modules\PostBudget\Support\Heads;
use App\Modules\PostBudget\Support\PreRevision;
use App\Modules\PostBudget\Support\StatementSheet;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Post-Budget → Issue (AnnotechERP 41, step 3): Commercial / Store issue
 * against a contract's budget — pick the contract, the item (a head, or one
 * accessory item), the jobs that have it, and the USD of each; with the
 * supplier, PI / WO number and date the issue is made, by whom it is
 * recorded. Issues are partial as often as not (budget 500, issued 400, 100
 * later); more than the budget is allowed (user, 2026-12-06) once the user
 * confirms the overrun, and it shows red. A wrong issue is cancelled with a
 * reason; its USD goes back to the balance and it stays in the log. Issuers
 * reach every buyer's budgets; a merchandiser reads the log of their own.
 * Yarn and Woven Fabric are issued by contract (user, 2026-12-07): one line
 * for the whole contract ("POOL:YARN"), spread over the jobs when saved.
 */
class IssueApiController extends ApiController
{
    use FindsBudgets;

    /** The budgets an issuer reaches: every one; otherwise the merchandiser's own buyers'. */
    private function reach(): Builder
    {
        return $this->caller()->can('postbudget.issue') ? PsbBudget::query() : $this->scoped();
    }

    /** Contracts with an open budget, newest first, each with its budget, issued and balance. */
    public function contracts(): JsonResponse
    {
        // The Contract Ledger reads it too (a merchandiser: their own buyers').
        $this->allowEither('postbudget.issue', 'postbudget.view');
        $budgets = $this->reach()->where('status', PsbBudget::OPEN)->get(['id', 'contract_no', 'buyer_name', 'budget_date']);
        $usd = PsbBudgetLine::query()->whereIn('budget_id', $budgets->pluck('id'))->groupBy('budget_id')->selectRaw('budget_id, sum(usd) as usd')->pluck('usd', 'budget_id');
        $issued = $this->issuedQuery()->whereIn('l.budget_id', $budgets->pluck('id'))->groupBy('l.budget_id')->selectRaw('l.budget_id as b, sum(psb_issue_lines.usd) as usd')->pluck('usd', 'b');
        $out = $budgets->groupBy(fn ($b) => mb_strtoupper($b->contract_no))->map(function (Collection $g) use ($usd, $issued) {
            $budget = $g->sum(fn ($b) => (float) ($usd[$b->id] ?? 0));
            $done = $g->sum(fn ($b) => (float) ($issued[$b->id] ?? 0));

            return ['contract_no' => $g->first()->contract_no, 'buyer' => $g->first()->buyer_name, 'budgets' => $g->count(), 'date' => $g->max('budget_date')?->toDateString(),
                'usd' => round($budget, 2), 'issued' => round($done, 2), 'balance' => round($budget - $done, 2)];
        })->sortByDesc('date')->values()->all();

        return ApiResponse::ok(['contracts' => $out]);
    }

    /**
     * One contract laid out for issue: each head's budget / issued / balance,
     * the items (a head, or an accessory item by name) with their balance,
     * and every line of each item with its job, budget and supplier.
     */
    public function contract(Request $request): JsonResponse
    {
        $this->allowEither('postbudget.issue', 'postbudget.view');
        $no = (string) $request->validate(['contract' => ['required', 'string', 'max:120']])['contract'];
        $budgets = $this->reach()->where('status', PsbBudget::OPEN)->whereRaw('upper(contract_no) = ?', [mb_strtoupper(trim($no))])
            ->with('jobs.lines')->orderBy('budget_seq')->get();
        if ($budgets->isEmpty()) {
            abort(404);
        }
        $issued = $this->issuedByLine($budgets->pluck('id')->all());
        // Step 6: a budget whose pre-budget is being revised (or revised, not yet followed) takes no issue.
        $held = PreRevision::held($budgets);
        $suppliers = MaterialSupplier::query()->whereIn('id', $budgets->flatMap(fn ($b) => $b->jobs->flatMap->lines->pluck('supplier_id'))->filter()->unique())->pluck('name', 'id');
        $items = [];
        $heads = array_fill_keys(Heads::ALL, ['usd' => 0.0, 'issued' => 0.0]);
        foreach ($budgets as $b) {
            foreach ($b->jobs as $j) {
                foreach ($j->lines as $l) {
                    $done = $issued[$l->id] ?? 0.0;
                    $heads[$l->head]['usd'] += $l->usd;
                    $heads[$l->head]['issued'] += $done;
                    $key = $l->head === Heads::ACC ? 'ACC:'.AccSheet::squash($l->item_name) : $l->head;
                    $items[$key] ??= ['key' => $key, 'head' => $l->head, 'name' => $l->head === Heads::ACC ? $l->item_name : null, 'usd' => 0.0, 'issued' => 0.0, 'lines' => []];
                    $items[$key]['usd'] += $l->usd;
                    $items[$key]['issued'] += $done;
                    $items[$key]['lines'][] = [
                        'line_id' => $l->id, 'budget_no' => $b->label(), 'held' => isset($held[$b->id]), 'job_no' => $j->job_no, 'style' => $j->style,
                        'detail' => $l->info['detail'] ?? null, 'supplier_id' => $l->supplier_id, 'supplier' => $suppliers[$l->supplier_id] ?? ($l->info['supplier_name'] ?? null),
                        'unit' => $l->info['unit'] ?? null, 'usd' => round($l->usd, 4), 'issued' => round($done, 4), 'balance' => round($l->usd - $done, 4),
                    ];
                }
            }
        }
        // Yarn / Woven Fabric: one line for the whole contract, not one per job.
        foreach (Heads::BY_CONTRACT as $head) {
            if (! isset($items[$head])) {
                continue;
            }
            $ls = collect($items[$head]['lines']);
            $sup = $ls->pluck('supplier_id')->filter()->unique();
            $items[$head]['lines'] = [[
                'line_id' => 'POOL:'.$head, 'pool' => $head, 'budget_no' => $ls->pluck('budget_no')->unique()->implode(', '), 'held' => $ls->contains('held', true),
                'job_no' => null, 'jobs' => $ls->pluck('job_no')->unique()->values()->all(), 'style' => $ls->pluck('style')->filter()->unique()->implode(', ') ?: null, 'detail' => null,
                'supplier_id' => $sup->count() === 1 ? $sup->first() : null, 'supplier' => $sup->count() === 1 ? $ls->firstWhere('supplier_id', $sup->first())['supplier'] : null, 'unit' => null,
                'usd' => round($ls->sum('usd'), 4), 'issued' => round($ls->sum('issued'), 4), 'balance' => round($ls->sum('usd') - $ls->sum('issued'), 4),
            ]];
        }
        $items = collect($items)->map(fn ($i) => ['usd' => round($i['usd'], 4), 'issued' => round($i['issued'], 4), 'balance' => round($i['usd'] - $i['issued'], 4)] + $i)
            ->sortBy(fn ($i) => [array_search($i['head'], Heads::ALL, true), mb_strtolower((string) $i['name'])])->values()->all();
        $recent = $this->logQuery()->whereRaw('upper(i.contract_no) = ?', [mb_strtoupper(trim($no))])->limit(200)->get();

        return ApiResponse::ok([
            'contract_no' => $budgets->first()->contract_no, 'buyer' => $budgets->first()->buyer_name, 'budgets' => $budgets->map(fn ($b) => $b->label())->all(),
            'heads' => collect($heads)->map(fn ($h, $k) => ['head' => $k, 'usd' => round($h['usd'], 2), 'issued' => round($h['issued'], 2), 'balance' => round($h['usd'] - $h['issued'], 2)])->values()->all(),
            'items' => $items, 'recent' => $this->logRows($recent),
            'held' => $budgets->filter(fn ($b) => isset($held[$b->id]))->map(fn ($b) => ['budget_no' => $b->label()] + $held[$b->id])->values()->all(),
            'can_cancel' => $this->caller()->can('postbudget.issue_cancel'),
        ]);
    }

    /** Suppliers for the issue form (Supplier Master). */
    public function suppliers(): JsonResponse
    {
        $this->allow('postbudget.issue');

        return ApiResponse::ok(MaterialSupplier::query()->where('active', true)->orderBy('name')->limit(3000)->get(['id', 'name'])->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->all());
    }

    /** An issue: lines of one contract's open budgets with their USD. An overrun must be confirmed. */
    public function store(Request $request): JsonResponse
    {
        $this->allow('postbudget.issue');
        $data = $request->validate([
            'contract_no' => ['required', 'string', 'max:120'], 'issue_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Dhaka')->addDays(1)->toDateString()],
            'supplier_id' => ['nullable', 'string', 'size:26'], 'ref_no' => ['nullable', 'string', 'max:120'], 'remarks' => ['nullable', 'string', 'max:1000'],
            'confirm_over' => ['nullable', 'boolean'],
            'lines' => ['required', 'array', 'min:1', 'max:500'], 'lines.*.usd' => ['required', 'numeric', 'gt:0', 'max:100000000'],
            // A job's line, or (Yarn / Woven Fabric) the contract's whole head.
            'lines.*.line_id' => ['nullable', 'required_without:lines.*.pool', 'string', 'size:26', 'distinct'], 'lines.*.pool' => ['nullable', Rule::in(Heads::BY_CONTRACT), 'distinct'],
        ], [], ['lines.*.usd' => __('postbudget.issue.f.usd'), 'issue_date' => __('postbudget.issue.f.date')]);
        $by = $this->caller()->auditUserId();

        $issue = DB::transaction(function () use ($data, $by): PsbIssue {
            DB::table('companies')->where('id', $this->caller()->companyId)->lockForUpdate()->value('id');
            $data['lines'] = $this->expandPools($data['lines'], $data['contract_no']);
            $ids = array_column($data['lines'], 'line_id');
            $lines = PsbBudgetLine::query()->whereKey($ids)->lockForUpdate()->get()->keyBy('id');
            $budgets = $this->reach()->whereIn('id', $lines->pluck('budget_id')->unique())->get()->keyBy('id');
            foreach ($data['lines'] as $i => $row) {
                $line = $lines->get($row['line_id']);
                $b = $line ? $budgets->get($line->budget_id) : null;
                if (! $b || $b->status !== PsbBudget::OPEN || mb_strtoupper(trim($b->contract_no)) !== mb_strtoupper(trim($data['contract_no']))) {
                    throw ValidationException::withMessages(["lines.{$i}.line_id" => __('postbudget.issue.v.line_gone')]);
                }
            }
            // Step 6: none against a budget whose pre-budget is being revised, or revised and not yet followed.
            foreach (PreRevision::held($budgets) as $id => $h) {
                throw ValidationException::withMessages(['lines' => __('postbudget.issue.v.pre_revising', ['budget' => $budgets[$id]->label(), 'pre' => $h['pre_no']])]);
            }
            // More than the balance is allowed (user, 2026-12-06), once confirmed.
            $issued = $this->issuedByLine($budgets->keys()->all());
            $over = [];
            foreach ($data['lines'] as $row) {
                $line = $lines[$row['line_id']];
                $after = ($issued[$line->id] ?? 0) + (float) $row['usd'];
                if ($after - $line->usd >= 0.005) {
                    $over[] = ['line_id' => $line->id, 'over' => round($after - $line->usd, 2)];
                }
            }
            if ($over !== [] && empty($data['confirm_over'])) {
                throw ValidationException::withMessages(['over' => __('postbudget.issue.v.over', ['usd' => number_format(array_sum(array_column($over, 'over')), 2)])]);
            }
            $supplier = ! empty($data['supplier_id']) ? MaterialSupplier::query()->find($data['supplier_id']) : null;
            $seq = (int) PsbIssue::query()->max('issue_seq') + 1;
            $one = $budgets->count() === 1 ? $budgets->first() : null;
            $issue = PsbIssue::query()->create([
                'issue_no' => sprintf('ISS-%06d', $seq), 'issue_seq' => $seq, 'contract_no' => $one?->contract_no ?? trim($data['contract_no']), 'budget_id' => $one?->id,
                'issue_date' => $data['issue_date'], 'supplier_id' => $supplier?->id, 'supplier_name' => $supplier?->name, 'ref_no' => trim((string) ($data['ref_no'] ?? '')) ?: null,
                'source' => PsbIssue::MANUAL, 'remarks' => trim((string) ($data['remarks'] ?? '')) ?: null, 'issued_by' => $by,
            ]);
            foreach ($data['lines'] as $row) {
                PsbIssueLine::query()->create(['issue_id' => $issue->id, 'budget_line_id' => $row['line_id'], 'usd' => round((float) $row['usd'], 4)]);
            }
            foreach ($budgets as $b) {
                $mine = collect($data['lines'])->filter(fn ($r) => $lines[$r['line_id']]->budget_id === $b->id);
                $this->log($b, 'ISSUE', [$issue->issue_no => [null, number_format($mine->sum('usd'), 2, '.', '').($issue->ref_no ? " · {$issue->ref_no}" : '').($over ? ' · OVER' : '')]], $by);
            }

            return $issue;
        });

        $this->touchBudgets($issue);

        return ApiResponse::created(['issue_no' => $issue->issue_no, 'usd' => round(array_sum(array_column($data['lines'], 'usd')), 2)]);
    }

    /** Cancel a wrong issue (with why): its USD goes back to the balance; it stays in the log. */
    public function cancel(Request $request, string $no): JsonResponse
    {
        $this->allow('postbudget.issue_cancel');
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $issue = PsbIssue::query()->where('issue_no', $no)->firstOrFail();
        $budgetIds = PsbBudgetLine::query()->whereIn('id', $issue->lines()->pluck('budget_line_id'))->pluck('budget_id')->unique();
        $budgets = $this->reach()->whereIn('id', $budgetIds)->get();
        if ($budgets->count() !== $budgetIds->count()) {
            abort(404);
        }
        if ($issue->cancelled_at) {
            throw ValidationException::withMessages(['issue' => __('postbudget.issue.v.cancelled')]);
        }
        $by = $this->caller()->auditUserId();
        DB::transaction(function () use ($issue, $budgets, $data, $by): void {
            $issue->forceFill(['cancelled_at' => now(), 'cancelled_by' => $by, 'cancel_reason' => trim($data['reason'])])->save();
            foreach ($budgets as $b) {
                $this->log($b, 'CANCEL', [$issue->issue_no => [null, trim($data['reason'])]], $by);
            }
        });

        $this->touchBudgets($issue);

        return ApiResponse::ok(['issue_no' => $issue->issue_no]);
    }

    /** Issue Log: one row per issue line, newest first, by date, contract, supplier, head or text. */
    public function issueLog(Request $request): JsonResponse
    {
        $this->allowEither('postbudget.issue', 'postbudget.view');
        $f = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'contract' => ['nullable', 'string', 'max:120'],
            'head' => ['nullable', Rule::in(Heads::ALL)], 'q' => ['nullable', 'string', 'max:120'], 'status' => ['nullable', Rule::in(['live', 'cancelled', 'all'])],
            'source' => ['nullable', Rule::in([PsbIssue::MANUAL, PsbIssue::IMPORT])],
        ]);
        $query = $this->logQuery()
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('i.issue_date', '>=', $v))->when($f['to'] ?? null, fn ($q, $v) => $q->where('i.issue_date', '<=', $v))
            ->when($f['contract'] ?? null, fn ($q, $v) => $q->whereRaw('upper(i.contract_no) like ?', ['%'.mb_strtoupper($v).'%']))
            ->when($f['head'] ?? null, fn ($q, $v) => $q->where('l.head', $v))
            ->when($f['source'] ?? null, fn ($q, $v) => $q->where('i.source', $v))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->whereRaw('upper(i.ref_no) like ?', ['%'.mb_strtoupper($v).'%'])->orWhereRaw('upper(i.supplier_name) like ?', ['%'.mb_strtoupper($v).'%'])
                ->orWhereRaw('upper(j.job_no) like ?', ['%'.mb_strtoupper($v).'%'])->orWhereRaw('upper(l.item_name) like ?', ['%'.mb_strtoupper($v).'%'])->orWhereRaw('upper(i.issue_no) like ?', ['%'.mb_strtoupper($v).'%'])));
        $status = $f['status'] ?? 'live';
        if ($status === 'live') {
            $query->whereNull('i.cancelled_at');
        } elseif ($status === 'cancelled') {
            $query->whereNotNull('i.cancelled_at');
        }

        return ApiResponse::ok(['rows' => $this->logRows($query->limit(2000)->get()), 'can_cancel' => $this->caller()->can('postbudget.issue_cancel')]);
    }

    /* ── helpers ─────────────────────────────────────────────────── */

    /**
     * A contract-wide Yarn / Woven Fabric row spread over the head's lines in
     * the contract's open budgets (ContractPool), merged with any job rows.
     *
     * @param  list<array{line_id?: ?string, pool?: ?string, usd: mixed}>  $rows
     * @return list<array{line_id: string, usd: float}>
     */
    private function expandPools(array $rows, string $contract): array
    {
        $out = [];
        foreach ($rows as $i => $row) {
            if (empty($row['pool'])) {
                $out[$row['line_id']] = ($out[$row['line_id']] ?? 0.0) + (float) $row['usd'];

                continue;
            }
            $lines = PsbBudgetLine::query()->where('head', $row['pool'])
                ->whereIn('budget_id', $this->reach()->where('status', PsbBudget::OPEN)->whereRaw('upper(contract_no) = ?', [mb_strtoupper(trim($contract))])->select('id'))
                ->lockForUpdate()->get(['id', 'budget_id', 'usd']);
            if ($lines->isEmpty()) {
                throw ValidationException::withMessages(["lines.{$i}.pool" => __('postbudget.issue.v.line_gone')]);
            }
            $issued = $this->issuedByLine($lines->pluck('budget_id')->unique()->values()->all());
            $spread = ContractPool::spread($lines->mapWithKeys(fn ($l) => [$l->id => (float) $l->usd])->all(), array_intersect_key($issued, $lines->keyBy('id')->all()), (float) $row['usd']);
            foreach ($spread as $id => $usd) {
                $out[$id] = ($out[$id] ?? 0.0) + $usd;
            }
        }

        return array_values(array_map(fn ($id, $usd) => ['line_id' => (string) $id, 'usd' => round($usd, 4)], array_keys($out), $out));
    }

    /** The Statement rows of the budgets an issue touches, worked out again. */
    private function touchBudgets(PsbIssue $issue): void
    {
        $ids = PsbBudgetLine::query()->whereIn('id', $issue->lines()->pluck('budget_line_id'))->pluck('budget_id')->unique();
        foreach (PsbBudget::query()->whereIn('id', $ids)->get() as $b) {
            StatementSheet::touch($b);
        }
    }

    private function issuedQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return PsbIssueLine::query()->join('psb_issues as i', 'i.id', '=', 'psb_issue_lines.issue_id')
            ->join('psb_budget_lines as l', 'l.id', '=', 'psb_issue_lines.budget_line_id')->whereNull('i.cancelled_at');
    }

    /** @param  list<string>  $budgetIds @return array<string, float> line id => issued USD */
    private function issuedByLine(array $budgetIds): array
    {
        return $this->issuedQuery()->whereIn('l.budget_id', $budgetIds ?: ['-'])->groupBy('psb_issue_lines.budget_line_id')
            ->selectRaw('psb_issue_lines.budget_line_id as line, sum(psb_issue_lines.usd) as usd')->pluck('usd', 'line')->map(fn ($v) => (float) $v)->all();
    }

    /** Issue lines with their issue, budget line, job and budget — only budgets this user reaches. */
    private function logQuery(): \Illuminate\Database\Query\Builder
    {
        $reach = $this->reach()->select('id');

        return DB::table('psb_issue_lines as x')->where('x.company_id', $this->caller()->companyId)
            ->join('psb_issues as i', 'i.id', '=', 'x.issue_id')->join('psb_budget_lines as l', 'l.id', '=', 'x.budget_line_id')
            ->join('psb_budget_jobs as j', 'j.id', '=', 'l.budget_job_id')->join('psb_budgets as b', 'b.id', '=', 'l.budget_id')
            ->whereIn('b.id', $reach)->leftJoin('users as u', 'u.id', '=', 'i.issued_by')->leftJoin('users as c', 'c.id', '=', 'i.cancelled_by')
            ->orderByDesc('i.issue_date')->orderByDesc('i.issue_seq')
            ->select(['x.id', 'x.usd', 'i.issue_no', 'i.issue_date', 'i.contract_no', 'i.supplier_name', 'i.ref_no', 'i.source', 'i.remarks', 'i.created_at', 'i.cancelled_at', 'i.cancel_reason',
                'u.name as issued_by', 'c.name as cancelled_by', 'l.head', 'l.item_name', 'l.usd as line_usd', 'j.job_no', 'b.budget_no', 'b.revision_no']);
    }

    /** @return list<array<string, mixed>> */
    private function logRows(Collection $rows): array
    {
        // A Yarn / Woven Fabric issue (by contract) is one row, its jobs listed, not one row per job.
        $rows = $rows->groupBy(fn ($r) => in_array($r->head, Heads::BY_CONTRACT, true) ? "{$r->issue_no}|{$r->head}|{$r->budget_no}" : $r->id)
            ->map(function (Collection $g) {
                $r = clone $g->first();
                if ($g->count() > 1 || in_array($r->head, Heads::BY_CONTRACT, true)) {
                    $r->usd = $g->sum(fn ($x) => (float) $x->usd);
                    $r->jobs = $g->pluck('job_no')->unique()->values()->all();
                    $r->job_no = implode(', ', $r->jobs);
                }

                return $r;
            })->values();

        return $rows->map(fn ($r) => [
            'id' => $r->id, 'issue_no' => $r->issue_no, 'date' => substr((string) $r->issue_date, 0, 10), 'contract_no' => $r->contract_no,
            'budget_no' => $r->budget_no.($r->revision_no ? "-R{$r->revision_no}" : ''), 'job_no' => $r->job_no, 'jobs' => $r->jobs ?? null, 'head' => $r->head, 'item' => $r->item_name,
            'supplier' => $r->supplier_name, 'ref_no' => $r->ref_no, 'usd' => round((float) $r->usd, 4), 'source' => $r->source, 'remarks' => $r->remarks,
            'by' => $r->issued_by, 'at' => $r->created_at ? \Carbon\CarbonImmutable::parse($r->created_at)->toIso8601String() : null,
            'cancelled' => $r->cancelled_at !== null, 'cancelled_by' => $r->cancelled_by, 'cancel_reason' => $r->cancel_reason,
        ])->values()->all();
    }
}
