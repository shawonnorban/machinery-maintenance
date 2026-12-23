<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Http\Controllers\Api;

use App\Modules\Merchandise\Models\Buyer;
use App\Modules\OrderSummary\Models\OsOrder;
use App\Modules\PostBudget\Http\Controllers\Api\Concerns\FindsBudgets;
use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PostBudget\Models\PsbBudgetJob;
use App\Modules\PostBudget\Models\PsbBudgetLine;
use App\Modules\PostBudget\Models\PsbChange;
use App\Modules\PostBudget\Models\PsbIssueLine;
use App\Modules\PostBudget\Support\Contracts;
use App\Modules\PostBudget\Support\Heads;
use App\Modules\PostBudget\Support\PreBudgetSource;
use App\Modules\PostBudget\Support\PreJobWriter;
use App\Modules\PostBudget\Support\PreRevision;
use App\Modules\PostBudget\Support\PostRevise;
use App\Modules\PostBudget\Models\PsbRevision;
use App\Modules\PreBudget\Models\PbBudget;
use App\Modules\PostBudget\Support\StatementSheet;
use App\Modules\PostBudget\Support\StyleRows;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use App\Shared\Http\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Post-Budget → Budget (AnnotechERP 41, step 1): pick a contract from Order
 * Summary (or type one that is not there), tick its jobs, type each manual
 * head's USD per job, and Save — the budget is numbered then
 * (PSB-<buyer>-<MMYY>-<seq>) and is open for issue at once (user,
 * 2026-12-06: no approval). A job sits in one open budget at a time. Every
 * change goes to the audit log. A merchandiser reaches their team's buyers;
 * view_all reaches every budget.
 */
class BudgetApiController extends ApiController
{
    use FindsBudgets;

    public function meta(): JsonResponse
    {
        $this->allowEither('postbudget.view', 'postbudget.create');
        $scope = $this->buyerScope();
        $buyers = Buyer::query()->where('active', true)->when($scope !== null, fn ($q) => $q->whereIn('id', $scope))
            ->orderBy('short_name')->orderBy('name')->get(['id', 'name', 'short_name']);

        return ApiResponse::ok([
            'heads' => Heads::ALL, 'manual' => Heads::MANUAL,
            'buyers' => $buyers->map(fn (Buyer $b) => ['id' => $b->id, 'name' => $b->short_name ?: $b->name])->values()->all(),
        ]);
    }

    /** The approved pre-budgets a post-budget can start from (user, 2026-12-07), each with the post-budget made from it. */
    public function preBudgets(): JsonResponse
    {
        $this->allowEither('postbudget.create', 'postbudget.update');

        return ApiResponse::ok(['pre_budgets' => PreBudgetSource::options($this->buyerScope())]);
    }

    /** One approved pre-budget as a post-budget starts it: contract, buyer, and its jobs with each head's USD. */
    public function preBudgetJobs(string $no): JsonResponse
    {
        $this->allowEither('postbudget.create', 'postbudget.update');
        $pb = $this->preBudget($no);

        return ApiResponse::ok([
            'budget_no' => $pb->label(), 'contract_no' => $pb->contract_no, 'buyer_id' => $pb->buyer_id, 'buyer' => $pb->buyer_name,
            'jobs' => PreBudgetSource::jobs($pb),
        ]);
    }

    /** An approved pre-budget of this user's buyers, by its number (PB-CNA-1126-0001, a revision -R1). */
    private function preBudget(string $label): PbBudget
    {
        $rev = 0;
        if (preg_match('/^(.*)-R(\d+)$/', $label, $m)) {
            [$label, $rev] = [$m[1], (int) $m[2]];
        }

        return PreBudgetSource::approved($this->buyerScope())->where('budget_no', $label)->where('revision_no', $rev)->first()
            ?? throw ValidationException::withMessages(['pre_budget_no' => __('postbudget.v.pre_budget_gone')]);
    }

    /** Order Summary's contracts the user reaches (the picker's list). */
    public function contracts(): JsonResponse
    {
        $this->allowEither('postbudget.create', 'postbudget.update');

        return ApiResponse::ok(['contracts' => Contracts::options($this->caller()->auditUserId(), $this->viewAll())]);
    }

    /** One contract's orders (jobs) in Order Summary, each with the open budget it is in already. */
    public function contractJobs(Request $request): JsonResponse
    {
        $this->allowEither('postbudget.create', 'postbudget.update');
        $data = $request->validate(['contract' => ['required', 'string', 'max:120'], 'budget' => ['nullable', 'string', 'max:60']]);
        $except = ! empty($data['budget']) ? $this->find($data['budget'])->id : null;

        return ApiResponse::ok(['jobs' => Contracts::jobs($data['contract'], $this->caller()->auditUserId(), $this->viewAll(), $except)]);
    }

    public function index(): JsonResponse
    {
        $this->allowEither('postbudget.view', 'postbudget.create');
        $budgets = $this->scoped()->where('status', '<>', PsbBudget::LEGACY)->with(['jobs.lines'])->latest('updated_at')->limit(500)->get();
        // Delete from the list (user, 2026-12-07): an open budget with no live issue, for postbudget.delete.
        $canDelete = $this->caller()->can('postbudget.delete');
        $issued = $canDelete && $budgets->isNotEmpty() ? PsbIssueLine::query()->join('psb_issues as i', 'i.id', '=', 'psb_issue_lines.issue_id')
            ->join('psb_budget_lines as l', 'l.id', '=', 'psb_issue_lines.budget_line_id')
            ->whereIn('l.budget_id', $budgets->pluck('id'))->whereNull('i.cancelled_at')
            ->distinct()->pluck('l.budget_id')->flip()->all() : [];

        return ApiResponse::ok($budgets->map(function (PsbBudget $b) use ($canDelete, $issued) {
            $t = Heads::totals($this->jobRows($b));

            return [
                'deletable' => $canDelete && $b->editable() && ! isset($issued[$b->id]), 'has_issues' => isset($issued[$b->id]),
                'pre_revision' => $b->pre_budget_id ? PreRevision::info($b) : null,
                'budget_no' => $b->label(), 'pre_budget_no' => $b->pre_budget_no, 'contract_no' => $b->contract_no, 'buyer' => $b->buyer_name, 'status' => $b->status,
                'budget_date' => $b->budget_date?->toDateString(), 'jobs' => $b->jobs->count(), 'job_nos' => $b->jobs->pluck('job_no')->all(),
                'qty' => $t['qty'], 'fob_value' => $t['fob_value'], 'total_cost' => $t['total_cost'], 'cm' => $t[Heads::CM], 'acc' => $t[Heads::ACC],
                'matched_pct' => $t['matched_pct'], 'matched' => $t['matched'], 'gap' => $t['gap'],
                'updated_at' => $b->updated_at?->toIso8601String(),
            ];
        })->all());
    }

    public function show(string $no): JsonResponse
    {
        $this->allowEither('postbudget.view', 'postbudget.create');

        return ApiResponse::ok($this->body($this->find($no)));
    }

    /** The budget's audit log, newest first. */
    public function history(string $no): JsonResponse
    {
        $this->allowEither('postbudget.view', 'postbudget.create');
        $b = $this->find($no);
        $rows = PsbChange::query()->where('subject', 'BUDGET')->where('subject_id', $b->id)->orderByDesc('changed_at')->limit(1000)->get();
        $names = DB::table('users')->whereIn('id', $rows->pluck('changed_by')->filter()->unique())->pluck('name', 'id');

        return ApiResponse::ok($rows->map(fn (PsbChange $c) => [
            'kind' => $c->kind, 'field' => $c->column_key, 'old' => $c->old_value, 'new' => $c->new_value,
            'by' => $names[$c->changed_by] ?? null, 'at' => $c->changed_at?->toIso8601String(), 'batch' => $c->batch,
        ])->all());
    }

    public function store(Request $request): JsonResponse
    {
        $this->allow('postbudget.create');
        $data = $this->validated($request);
        $by = $this->caller()->auditUserId();
        // From an approved pre-budget (user, 2026-12-07): one post-budget each; its buyer unless the jobs say otherwise.
        $pb = ! empty($data['pre_budget_no']) ? $this->preBudget($data['pre_budget_no']) : null;
        if ($pb && empty($data['buyer_id'])) {
            $data['buyer_id'] = $pb->buyer_id;
        }
        $snapshot = $pb ? PreBudgetSource::snapshot($pb) : null;
        [$buyer, $jobs] = $this->resolve($data, null, $snapshot);

        $budget = DB::transaction(function () use ($data, $buyer, $jobs, $by, $pb, $snapshot): PsbBudget {
            DB::table('companies')->where('id', $this->caller()->companyId)->lockForUpdate()->value('id');
            // One post-budget per pre-budget, whichever revision it was made from (step 6: a post-budget follows the revisions).
            if ($pb && ($made = PsbBudget::query()->whereIn('pre_budget_id', PbBudget::query()->where('budget_no', $pb->budget_no)->select('id'))->first())) {
                throw ValidationException::withMessages(['pre_budget_no' => __('postbudget.v.pre_budget_used', ['pre' => $pb->label(), 'post' => $made->label()])]);
            }
            $this->assertFree($jobs, null);
            $seq = (int) PsbBudget::withTrashed()->max('budget_seq') + 1;
            $code = Str::upper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($buyer->code ?: $buyer->short_name ?: 'XX'))) ?: 'XX';
            // The pre-budget's own number (user, 2026-12-07): PB-CNA-1226-0006 → PSB-CNA-1226-0006. One typed by hand: its own "M" series, never in the way of one.
            $number = $pb ? self::numberOf($pb->budget_no) : sprintf('PSB-%s-%s-M%04d', $code, now('Asia/Dhaka')->format('my'), $seq);
            if (PsbBudget::query()->where('budget_no', $number)->where('revision_no', 0)->exists()) {
                throw ValidationException::withMessages(['pre_budget_no' => __('postbudget.v.number_taken', ['no' => $number])]);
            }
            $b = PsbBudget::query()->create([
                'budget_no' => $number, 'budget_seq' => $seq, 'revision_no' => 0,
                'status' => PsbBudget::OPEN, 'pre_budget_id' => $pb?->id, 'pre_budget_no' => $pb?->label(), 'pre_snapshot' => $snapshot, 'contract_no' => trim($data['contract_no']), 'buyer_id' => $buyer->id, 'buyer_name' => $buyer->short_name ?: $buyer->name,
                'budget_date' => $data['budget_date'], 'remarks' => $this->text($data['remarks'] ?? null), 'version' => 1, 'created_by' => $by, 'updated_by' => $by,
            ]);
            $changes = $this->syncJobs($b, $jobs);
            $this->log($b, 'CREATE', ['contract_no' => [null, $b->contract_no]] + ($pb ? ['pre_budget' => [null, $pb->label()]] : []) + $changes, $by);

            return $b;
        });
        StatementSheet::touch($budget);
        PreJobWriter::write($budget, $by);

        return ApiResponse::created(['budget_no' => $budget->label()]);
    }

    public function update(Request $request, string $no): JsonResponse
    {
        $this->allow('postbudget.update');
        $b = $this->find($no);
        if (! $b->editable()) {
            throw ValidationException::withMessages(['budget' => __('postbudget.v.locked')]);
        }
        $data = $this->validated($request, true);
        if ((int) $data['version'] !== $b->version) {
            return ApiResponse::error(ErrorCode::CONFLICT, __('postbudget.v.conflict'), status: 409);
        }
        $by = $this->caller()->auditUserId();
        [$buyer, $jobs] = $this->resolve($data, $b, $b->pre_snapshot);

        DB::transaction(function () use ($b, $data, $buyer, $jobs, $by): void {
            DB::table('companies')->where('id', $this->caller()->companyId)->lockForUpdate()->value('id');
            $this->assertFree($jobs, $b->id);
            $changes = [];
            $header = ['contract_no' => trim($data['contract_no']), 'buyer_name' => $buyer->short_name ?: $buyer->name, 'budget_date' => $data['budget_date'], 'remarks' => $this->text($data['remarks'] ?? null)];
            foreach ($header as $f => $v) {
                $old = $f === 'budget_date' ? $b->budget_date?->toDateString() : $b->{$f};
                if ((string) ($old ?? '') !== (string) ($v ?? '')) {
                    $changes[$f] = [$old, $v];
                }
            }
            $b->fill($header + ['buyer_id' => $buyer->id]);
            $changes += $this->syncJobs($b, $jobs);
            $b->forceFill(['version' => $b->version + 1, 'updated_by' => $by])->save();
            if ($changes !== []) {
                $this->log($b, 'EDIT', $changes, $by);
            }
        });
        StatementSheet::touch($b);
        PreJobWriter::write($b, $by);

        return ApiResponse::ok($this->body($b->fresh()));
    }

    public function destroy(string $no): JsonResponse
    {
        $this->allow('postbudget.delete');
        $b = $this->find($no);
        if (! $b->editable()) {
            throw ValidationException::withMessages(['budget' => __('postbudget.v.locked')]);
        }
        if ($this->issuedByLine($b) !== []) {
            throw ValidationException::withMessages(['budget' => __('postbudget.v.has_issues')]);
        }
        $by = $this->caller()->auditUserId();
        DB::transaction(function () use ($b, $by): void {
            $this->log($b, 'DELETE', ['budget_no' => [$b->label(), null]], $by);
            $b->forceFill(['updated_by' => $by])->save();
            $b->delete();
        });

        return ApiResponse::ok(['deleted' => $b->label()]);
    }

    /** A post-budget's number from its pre-budget's: PB-CNA-1226-0006 → PSB-CNA-1226-0006. */
    public static function numberOf(string $preBudgetNo): string
    {
        return 'PSB-'.preg_replace('/^PB-/i', '', trim($preBudgetNo));
    }

    /* ── accessories edited by hand (user, 2026-12-08) ─────────────── */

    /** What an accessory line is picked from: the accessory item master and the suppliers. */
    public function accessoryOptions(): JsonResponse
    {
        $this->allow('postbudget.accessories');

        return ApiResponse::ok([
            'items' => DB::table('pb_accessory_items')->where('company_id', $this->caller()->companyId)->where('active', true)->orderBy('name')->get(['id', 'name', 'uom'])
                ->map(fn ($i) => ['id' => $i->id, 'name' => $i->name, 'unit' => $i->uom])->all(),
            'suppliers' => DB::table('mp_suppliers')->where('company_id', $this->caller()->companyId)->where('active', true)->orderBy('name')->limit(3000)->get(['id', 'name'])
                ->map(fn ($x) => ['id' => $x->id, 'name' => $x->name])->all(),
        ]);
    }

    /**
     * A post-budget's accessories as edited (user, 2026-12-08: the cost
     * sheet import may need changing; postbudget.accessories, the
     * Merchandising Head for now): every line of every job, changed, added or
     * left out (deleted). A line issued against keeps its place and never
     * goes below what is issued. Every change is logged.
     */
    public function saveAccessories(Request $request, string $no): JsonResponse
    {
        $this->allow('postbudget.accessories');
        $b = $this->find($no);
        if (! $b->editable()) {
            throw ValidationException::withMessages(['budget' => __('postbudget.v.locked')]);
        }
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'lines' => ['present', 'array', 'max:3000'],
            'lines.*.id' => ['nullable', 'string', 'size:26'], 'lines.*.job_no' => ['required', 'string', 'max:60'],
            'lines.*.item' => ['required', 'string', 'max:255'], 'lines.*.accessory_item_id' => ['nullable', 'string', 'size:26'],
            'lines.*.detail' => ['nullable', 'string', 'max:255'], 'lines.*.supplier_id' => ['nullable', 'string', 'size:26'],
            'lines.*.nominated' => ['nullable', 'string', 'max:40'], 'lines.*.unit' => ['nullable', 'string', 'max:20'],
            'lines.*.rate' => ['nullable', 'numeric', 'min:0', 'max:100000000'], 'lines.*.cost_dz' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'lines.*.usd' => ['required', 'numeric', 'min:0', 'max:100000000'], 'lines.*.remarks' => ['nullable', 'string', 'max:500'],
        ], [], ['lines.*.item' => __('postbudget.acc.item'), 'lines.*.usd' => __('postbudget.acc.usd'), 'lines.*.job_no' => __('postbudget.f.job_no')]);
        if ((int) $data['version'] !== $b->version) {
            return ApiResponse::error(ErrorCode::CONFLICT, __('postbudget.v.conflict'), status: 409);
        }
        $by = $this->caller()->auditUserId();
        DB::transaction(function () use ($b, $data, $by): void {
            DB::table('companies')->where('id', $this->caller()->companyId)->lockForUpdate()->value('id');
            $jobs = $b->jobs()->get()->keyBy(fn ($j) => mb_strtoupper($j->job_no));
            $existing = PsbBudgetLine::query()->where('budget_id', $b->id)->where('head', Heads::ACC)->lockForUpdate()->get()->keyBy('id');
            $issued = $this->issuedByLine($b);
            $items = DB::table('pb_accessory_items')->where('company_id', $this->caller()->companyId)->whereIn('id', array_filter(array_column($data['lines'], 'accessory_item_id')))->pluck('name', 'id');
            $suppliers = DB::table('mp_suppliers')->where('company_id', $this->caller()->companyId)->whereIn('id', array_filter(array_column($data['lines'], 'supplier_id')))->pluck('name', 'id');
            $kept = [];
            $changes = [];
            $order = [];
            foreach ($data['lines'] as $i => $row) {
                $job = $jobs->get(mb_strtoupper(trim($row['job_no'])));
                if (! $job) {
                    throw ValidationException::withMessages(["lines.{$i}.job_no" => __('postbudget.v.acc_job_gone', ['job' => $row['job_no']])]);
                }
                $line = ! empty($row['id']) ? $existing->get($row['id']) : null;
                if (! empty($row['id']) && ! $line) {
                    throw ValidationException::withMessages(["lines.{$i}.id" => __('postbudget.v.acc_line_gone')]);
                }
                $done = $line ? (float) ($issued[$line->id] ?? 0) : 0.0;
                $usd = round((float) $row['usd'], 4);
                if ($usd + 0.00005 < $done) {
                    throw ValidationException::withMessages(["lines.{$i}.usd" => __('postbudget.v.acc_below_issued', ['item' => $row['item'], 'issued' => number_format($done, 2)])]);
                }
                if ($line && $line->budget_job_id !== $job->id && $done > 0) {
                    throw ValidationException::withMessages(["lines.{$i}.job_no" => __('postbudget.v.acc_issued_job', ['item' => $row['item']])]);
                }
                $itemId = ! empty($row['accessory_item_id']) && isset($items[$row['accessory_item_id']]) ? $row['accessory_item_id'] : null;
                $supplierId = ! empty($row['supplier_id']) && isset($suppliers[$row['supplier_id']]) ? $row['supplier_id'] : null;
                $info = array_merge($line?->info ?? [], [
                    'detail' => $this->text($row['detail'] ?? null), 'nominated' => $this->text($row['nominated'] ?? null), 'unit' => $this->text($row['unit'] ?? null),
                    'rate' => isset($row['rate']) ? (float) $row['rate'] : null, 'cost_dz' => isset($row['cost_dz']) ? (float) $row['cost_dz'] : null,
                    'remarks' => $this->text($row['remarks'] ?? null), 'supplier_name' => $supplierId ? $suppliers[$supplierId] : ($line?->info['supplier_name'] ?? null),
                ]);
                $order[$job->id] = ($order[$job->id] ?? 0) + 1;
                $fields = ['budget_job_id' => $job->id, 'accessory_item_id' => $itemId, 'item_name' => mb_substr(trim($row['item']), 0, 255), 'supplier_id' => $supplierId, 'usd' => $usd,
                    'info' => array_filter($info, fn ($v) => $v !== null && $v !== ''), 'sort_order' => $order[$job->id]];
                $label = "{$job->job_no} ".trim($row['item']);
                if (! $line) {
                    $line = PsbBudgetLine::query()->create(['budget_id' => $b->id, 'head' => Heads::ACC] + $fields);
                    $changes["ACC {$label}"] = [null, number_format($usd, 2, '.', '')];
                } else {
                    foreach (['item_name' => 'item', 'usd' => 'usd', 'supplier_id' => 'supplier', 'budget_job_id' => 'job'] as $f => $name) {
                        if ((string) ($line->{$f} ?? '') !== (string) ($fields[$f] ?? '') && ! ($f === 'usd' && abs((float) $line->usd - $usd) < 0.00005)) {
                            $changes["ACC {$label} {$name}"] = [$f === 'supplier_id' ? ($line->info['supplier_name'] ?? null) : ($f === 'budget_job_id' ? $jobs->firstWhere('id', $line->budget_job_id)?->job_no : $line->{$f}),
                                $f === 'supplier_id' ? ($info['supplier_name'] ?? null) : ($f === 'budget_job_id' ? $job->job_no : $fields[$f])];
                        }
                    }
                    $line->forceFill($fields)->save();
                }
                $kept[$line->id] = true;
            }
            foreach ($existing as $id => $line) {
                if (isset($kept[$id])) {
                    continue;
                }
                if (($issued[$id] ?? 0) > 0) {
                    throw ValidationException::withMessages(['lines' => __('postbudget.v.acc_delete_issued', ['item' => $line->item_name])]);
                }
                $changes['ACC '.($jobs->firstWhere('id', $line->budget_job_id)?->job_no ?? '').' '.$line->item_name] = [number_format($line->usd, 2, '.', ''), null];
                $line->delete();
            }
            $b->forceFill(['version' => $b->version + 1, 'updated_by' => $by])->save();
            if ($changes !== []) {
                $this->log($b, 'ACC_EDIT', $changes, $by);
            }
        });
        StatementSheet::touch($b);

        return ApiResponse::ok($this->body($b->fresh()));
    }

    /* ── close / reopen, and the pre-budgets still waiting (step 7) ── */

    /**
     * Close a post-budget when its contract is done (user plan 2026-12-07):
     * no more edits, no more issue; the Statement shows it Closed. What is
     * still to issue is told in the log. Reopened by the same grant.
     */
    public function close(Request $request, string $no): JsonResponse
    {
        $this->allow('postbudget.close');
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $b = $this->find($no);
        if ($b->status !== PsbBudget::OPEN) {
            throw ValidationException::withMessages(['budget' => __('postbudget.v.not_open')]);
        }
        $by = $this->caller()->auditUserId();
        $b->loadMissing('jobs.lines');
        $left = round(Heads::totals($this->jobRows($b))['total_cost'] - array_sum($this->issuedByLine($b)), 2);
        DB::transaction(function () use ($b, $by, $data, $left): void {
            $b->forceFill(['status' => PsbBudget::CLOSED, 'version' => $b->version + 1, 'updated_by' => $by])->save();
            $this->log($b, 'CLOSE', ['status' => [PsbBudget::OPEN, PsbBudget::CLOSED], 'left' => [null, number_format($left, 2, '.', '')]] + (! empty($data['reason']) ? ['reason' => [null, trim($data['reason'])]] : []), $by);
        });
        StatementSheet::touch($b);

        return ApiResponse::ok($this->body($b->fresh()));
    }

    /** Reopen a closed post-budget: open for edits and issue again (its jobs must not be in another open budget meanwhile). */
    public function reopen(string $no): JsonResponse
    {
        $this->allow('postbudget.close');
        $b = $this->find($no);
        if ($b->status !== PsbBudget::CLOSED) {
            throw ValidationException::withMessages(['budget' => __('postbudget.v.not_closed')]);
        }
        $by = $this->caller()->auditUserId();
        DB::transaction(function () use ($b, $by): void {
            DB::table('companies')->where('id', $this->caller()->companyId)->lockForUpdate()->value('id');
            $this->assertFree($b->jobs()->get(['job_no'])->map(fn ($j) => ['job_no' => $j->job_no])->all(), $b->id);
            $b->forceFill(['status' => PsbBudget::OPEN, 'version' => $b->version + 1, 'updated_by' => $by])->save();
            $this->log($b, 'REOPEN', ['status' => [PsbBudget::CLOSED, PsbBudget::OPEN]], $by);
        });
        StatementSheet::touch($b);

        return ApiResponse::ok($this->body($b->fresh()));
    }

    /** Approved pre-budgets with no post-budget yet, waiting longest first (step 7). */
    public function awaiting(): JsonResponse
    {
        $this->allowEither('postbudget.view', 'postbudget.create');

        return ApiResponse::ok(['rows' => PreBudgetSource::awaiting($this->buyerScope())]);
    }

    /* ── revise after the pre-budget's (step 6) ───────────────────── */

    /** The revise to review: each job and head — now, the pre-budget before and after, the change, the post-budget after. */
    public function revisePreview(string $no): JsonResponse
    {
        $this->allow('postbudget.update');
        $b = $this->find($no);
        $state = PreRevision::state($b);
        if (! $b->editable() || ($state['state'] ?? null) !== 'ready') {
            throw ValidationException::withMessages(['budget' => __('postbudget.v.revise_not_ready')]);
        }

        return ApiResponse::ok(PostRevise::preview($b, $state['pre']) + ['manual' => Heads::MANUAL]);
    }

    /**
     * The revise saved: the post-budget as it was kept (psb_revisions), its
     * jobs and heads as reviewed, now following the pre-budget's new revision
     * (its number, its figures kept for Pre vs Post) and numbered with it
     * (PSB-…-R1). Its issues stay where they are; issue opens again.
     */
    public function revise(Request $request, string $no): JsonResponse
    {
        $this->allow('postbudget.update');
        $b = $this->find($no);
        $state = PreRevision::state($b);
        if (! $b->editable() || ($state['state'] ?? null) !== 'ready') {
            throw ValidationException::withMessages(['budget' => __('postbudget.v.revise_not_ready')]);
        }
        $data = $this->validated($request, true);
        if ((int) $data['version'] !== $b->version) {
            return ApiResponse::error(ErrorCode::CONFLICT, __('postbudget.v.conflict'), status: 409);
        }
        $pre = $state['pre'];
        $snapshot = PreBudgetSource::snapshot($pre);
        $by = $this->caller()->auditUserId();
        [$buyer, $jobs] = $this->resolve($data, $b, $snapshot, false);
        // A job's style rows follow too: each style its own change, the job as reviewed the total (2026-12-23).
        $before = $b->jobs()->get()->keyBy(fn (PsbBudgetJob $j) => mb_strtoupper($j->job_no));
        $shares = StyleRows::shares($before->mapWithKeys(fn (PsbBudgetJob $j) => [$j->id => ['keys' => $j->pre_keys ?? [], 'qty' => (float) $j->qty, 'rows' => $j->style_rows]])->all());
        foreach ($jobs as &$jj) {
            $was = $before->get(mb_strtoupper($jj['job_no']));
            $had = $was?->style_rows;
            if ($had && count($had) > 1) {
                $rows = StyleRows::revise($had, $b->pre_snapshot['jobs'] ?? [], $snapshot['jobs'] ?? [], $jj, $jj['pre_keys'], $shares[$was->id] ?? []);
                $jj['rows'] = count($rows) > 1 ? $rows : [$jj['rows'][0]];
            }
        }
        unset($jj);

        DB::transaction(function () use ($b, $data, $buyer, $jobs, $by, $pre, $snapshot): void {
            DB::table('companies')->where('id', $this->caller()->companyId)->lockForUpdate()->value('id');
            $this->assertFree($jobs, $b->id);
            if (PsbBudget::query()->where('budget_no', $b->budget_no)->where('revision_no', $pre->revision_no)->whereKeyNot($b->id)->exists()) {
                throw ValidationException::withMessages(['budget' => __('postbudget.v.number_taken', ['no' => $b->budget_no.'-R'.$pre->revision_no])]);
            }
            $from = $b->label();
            $preFrom = $b->pre_budget_no;
            PsbRevision::query()->create(['budget_id' => $b->id, 'revision_no' => $b->revision_no, 'label' => $from, 'pre_budget_no' => $b->pre_budget_no,
                'snapshot' => PostRevise::freeze($b), 'revised_by' => $by, 'revised_at' => now()]);
            $b->fill(['contract_no' => trim($data['contract_no']), 'buyer_id' => $buyer->id, 'buyer_name' => $buyer->short_name ?: $buyer->name, 'budget_date' => $data['budget_date'], 'remarks' => $this->text($data['remarks'] ?? null)]);
            $changes = $this->syncJobs($b, $jobs);
            $b->forceFill(['revision_no' => (int) $pre->revision_no, 'pre_budget_id' => $pre->id, 'pre_budget_no' => $pre->label(), 'pre_snapshot' => $snapshot,
                'version' => $b->version + 1, 'updated_by' => $by])->save();
            $this->log($b, 'REVISE', ['revision' => [$from, $b->label()], 'pre_budget' => [$preFrom, $pre->label()]] + $changes, $by);
        });
        StatementSheet::touch($b);
        PreJobWriter::write($b, $by);

        return ApiResponse::ok(['budget_no' => $b->label()]);
    }

    /** The revisions left behind, oldest first, each with its jobs and totals; and the post-budget now. */
    public function revisions(string $no): JsonResponse
    {
        $this->allowEither('postbudget.view', 'postbudget.create');
        $b = $this->find($no);
        $rows = PsbRevision::query()->where('budget_id', $b->id)->orderBy('revision_no')->get();
        $names = DB::table('users')->whereIn('id', $rows->pluck('revised_by')->filter()->unique())->pluck('name', 'id');

        return ApiResponse::ok([
            'revisions' => $rows->map(fn (PsbRevision $r) => ['revision_no' => $r->revision_no, 'label' => $r->label, 'pre_budget_no' => $r->pre_budget_no,
                'revised_by' => $names[$r->revised_by] ?? null, 'revised_at' => $r->revised_at?->toIso8601String(), 'jobs' => $r->snapshot['jobs'] ?? [], 'totals' => $r->snapshot['totals'] ?? []])->all(),
            'current' => ['label' => $b->label(), 'pre_budget_no' => $b->pre_budget_no] + array_intersect_key(PostRevise::freeze($b), ['jobs' => true, 'totals' => true]),
        ]);
    }

    /* ── reading ─────────────────────────────────────────────────── */

    /** @return list<array{id: string, os_order_id: ?string, job_no: string, style: ?string, qty: float, fob_value: float, heads: array<string, float>, acc_lines: int}> */
    private function jobRows(PsbBudget $b): array
    {
        $snap = $b->pre_snapshot['jobs'] ?? [];

        return $b->jobs->map(function (PsbBudgetJob $j) use ($snap) {
            $heads = array_fill_keys(Heads::ALL, 0.0);
            $set = [];
            foreach ($j->lines as $l) {
                $heads[$l->head] += $l->usd;
                $set[$l->head] = true;
            }

            return [
                'id' => $j->id, 'os_order_id' => $j->os_order_id, 'job_no' => $j->job_no, 'style' => $j->style, 'qty' => $j->qty, 'fob_value' => $j->fob_value,
                // Step 5b: its styles, the pre rows it came from, and whether its Job No is the pre-budget's (then fixed).
                'styles' => $j->styles ?: array_values(array_filter([$j->style])), 'pre_keys' => $j->pre_keys ?? [],
                // A row per style, each with its own Qty, Value and heads (null: one style, the job is the row).
                'rows' => $j->style_rows ?: null,
                'job_locked' => collect($j->pre_keys ?? [])->contains(fn ($k) => ! empty($snap[$k]['job_no'])),
                // A manual head with no line is blank on the screen, not 0.
                'heads' => $heads, 'typed' => array_keys($set), 'acc_lines' => $j->lines->where('head', Heads::ACC)->count(),
            ];
        })->values()->all();
    }

    /**
     * What is issued on each of the budget's lines (cancelled issues left out).
     *
     * @return array<string, float> line id => USD
     */
    private function issuedByLine(PsbBudget $b): array
    {
        return PsbIssueLine::query()->join('psb_issues as i', 'i.id', '=', 'psb_issue_lines.issue_id')
            ->join('psb_budget_lines as l', 'l.id', '=', 'psb_issue_lines.budget_line_id')
            ->where('l.budget_id', $b->id)->whereNull('i.cancelled_at')
            ->groupBy('psb_issue_lines.budget_line_id')->selectRaw('psb_issue_lines.budget_line_id as line, sum(psb_issue_lines.usd) as usd')
            ->pluck('usd', 'line')->map(fn ($v) => (float) $v)->all();
    }

    /** @return array<string, mixed> */
    private function body(PsbBudget $b): array
    {
        $b->loadMissing('jobs.lines');
        $jobs = $this->jobRows($b);
        $issued = $this->issuedByLine($b);
        $supplierNames = DB::table('mp_suppliers')->whereIn('id', $b->jobs->flatMap->lines->pluck('supplier_id')->filter()->unique())->pluck('name', 'id');
        // Jobs with an issue made in the app on their accessories: those lines are not deleted (2026-12-23).
        $manualJobs = DB::table('psb_issue_lines')->join('psb_issues as i', 'i.id', '=', 'psb_issue_lines.issue_id')->join('psb_budget_lines as l', 'l.id', '=', 'psb_issue_lines.budget_line_id')
            ->where('l.budget_id', $b->id)->where('l.head', Heads::ACC)->where('i.source', 'MANUAL')->whereNull('i.cancelled_at')->distinct()->pluck('l.budget_job_id')->flip();
        // The accessories lines (the import's), job by job, with what is issued and left.
        $acc = $b->jobs->map(fn (PsbBudgetJob $j) => [
            'job_no' => $j->job_no,
            // The job's styles (one job, several styles — 2026-12-23) and the sheets its lines came from.
            'styles' => array_values(array_filter(array_unique(array_map(fn ($r) => $r['style'] ?? null, $j->style_rows ?: [['style' => $j->style]])))),
            'sheets' => $j->lines->where('head', Heads::ACC)->map(fn ($l) => $l->info['sheet'] ?? null)->filter()->unique()->values()->all(),
            'clearable' => ! isset($manualJobs[$j->id]),
            'lines' => $j->lines->where('head', Heads::ACC)->sortBy('sort_order')->values()->map(fn (PsbBudgetLine $l) => [
                'id' => $l->id, 'item' => $l->item_name, 'detail' => $l->info['detail'] ?? null, 'known' => $l->accessory_item_id !== null,
                // For the editor (postbudget.accessories): the master links and the rest of what the line keeps.
                'accessory_item_id' => $l->accessory_item_id, 'supplier_id' => $l->supplier_id, 'nominated' => $l->info['nominated'] ?? null, 'remarks' => $l->info['remarks'] ?? null,
                'supplier' => $supplierNames[$l->supplier_id] ?? ($l->info['supplier_name'] ?? null), 'unit' => $l->info['unit'] ?? null,
                'rate' => $l->info['rate'] ?? null, 'cost_dz' => $l->info['cost_dz'] ?? null, 'usd' => $l->usd,
                'issued' => round($issued[$l->id] ?? 0, 4), 'balance' => round($l->usd - ($issued[$l->id] ?? 0), 4),
            ])->all(),
        ])->filter(fn ($g) => $g['lines'] !== [])->values()->all();
        foreach ($jobs as &$row) {
            $row['issued'] = round(array_sum(array_map(fn ($id) => $issued[$id] ?? 0, $b->jobs->firstWhere('id', $row['id'])->lines->pluck('id')->all())), 4);
        }
        unset($row);
        $names = DB::table('users')->whereIn('id', array_filter([$b->created_by, $b->updated_by]))->pluck('name', 'id');

        return [
            'budget_no' => $b->label(), 'status' => $b->status, 'version' => $b->version, 'editable' => $b->editable() && $this->caller()->can('postbudget.update'),
            'deletable' => $b->editable() && $this->caller()->can('postbudget.delete'),
            'contract_no' => $b->contract_no, 'buyer_id' => $b->buyer_id, 'buyer' => $b->buyer_name, 'budget_date' => $b->budget_date?->toDateString(), 'remarks' => $b->remarks,
            'pre_budget_no' => $b->pre_budget_no,
            // The heads each pre-budget row has a value on; the others take none (2026-12-23).
            'pre_heads' => $b->pre_snapshot ? PreBudgetSource::openHeads($b->pre_snapshot) : null,
            // Step 6: the pre-budget's newer revision (revising: issue held; ready: revise this), and how many revisions are kept.
            'pre_revision' => PreRevision::info($b), 'revisions' => PsbRevision::query()->where('budget_id', $b->id)->count(),
            // Step 7: close / reopen (postbudget.close).
            'can_close' => $b->status === PsbBudget::OPEN && $this->caller()->can('postbudget.close'),
            'can_edit_acc' => $b->editable() && $this->caller()->can('postbudget.accessories'),
            'can_reopen' => $b->status === PsbBudget::CLOSED && $this->caller()->can('postbudget.close'),
            'created_by' => $names[$b->created_by] ?? null, 'created_at' => $b->created_at?->toIso8601String(),
            'updated_by' => $names[$b->updated_by] ?? null, 'updated_at' => $b->updated_at?->toIso8601String(),
            'jobs' => $jobs, 'totals' => Heads::totals($jobs) + ['issued' => round(array_sum($issued), 4)], 'accessories' => $acc,
            'importable' => $b->editable() && $this->caller()->can('postbudget.update'),
            'can_issue' => $b->status === PsbBudget::OPEN && $this->caller()->can('postbudget.issue'),
        ];
    }

    /* ── writing ─────────────────────────────────────────────────── */

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $update = false): array
    {
        $usd = ['nullable', 'numeric', 'min:0', 'max:100000000'];
        $rules = [
            'contract_no' => ['required', 'string', 'max:120'], 'buyer_id' => ['nullable', 'string', 'size:26'], 'pre_budget_no' => ['nullable', 'string', 'max:60'], 'budget_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Dhaka')->addDays(31)->toDateString()],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'jobs' => ['required', 'array', 'min:1', 'max:300'],
            'jobs.*.os_order_id' => ['nullable', 'string', 'size:26'], 'jobs.*.job_no' => ['required', 'string', 'max:60'], 'jobs.*.style' => ['nullable', 'string', 'max:255'],
            'jobs.*.qty' => ['nullable', 'numeric', 'min:0', 'max:100000000'], 'jobs.*.fob_value' => $usd,
            'jobs.*.heads' => ['nullable', 'array'],
            // Step 5b: the pre-budget rows (styles) a job came from, and its styles; rows with the same Job No become one job.
            'jobs.*.pre_key' => ['nullable', 'string', 'max:300'], 'jobs.*.pre_keys' => ['nullable', 'array', 'max:100'], 'jobs.*.pre_keys.*' => ['string', 'max:300'],
            'jobs.*.styles' => ['nullable', 'array', 'max:100'], 'jobs.*.styles.*' => ['nullable', 'string', 'max:255'],
        ];
        foreach (Heads::MANUAL as $h) {
            $rules["jobs.*.heads.{$h}"] = $usd;
        }
        if ($update) {
            $rules['version'] = ['required', 'integer'];
        }
        $names = ['jobs.*.job_no' => __('postbudget.f.job_no'), 'contract_no' => __('postbudget.f.contract_no'), 'budget_date' => __('postbudget.f.budget_date')];
        // "Row 2 CM", not "jobs.1.heads.CM".
        foreach (array_keys((array) $request->input('jobs', [])) as $i) {
            if (is_int($i)) {
                $row = __('postbudget.import.row').' '.($i + 1);
                $names["jobs.{$i}.fob_value"] = $row.' '.__('postbudget.f.fob_value');
                foreach (Heads::MANUAL as $h) {
                    $names["jobs.{$i}.heads.{$h}"] = $row.' '.__("postbudget.heads.{$h}");
                }
            }
        }
        $data = $request->validate($rules, [], $names);
        ksort($data['jobs']);
        $data['jobs'] = array_values($data['jobs']);

        return $data;
    }

    /**
     * The buyer and the jobs as saved: an Order Summary order's job keeps its
     * order (and its Job No from there); a typed one is checked for a twin.
     * The buyer is the orders' (one buyer only), else the one picked.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: Buyer, 1: list<array<string, mixed>>}
     */
    private function resolve(array $data, ?PsbBudget $b, ?array $snapshot = null, bool $preHeadsOnly = true): array
    {
        $open = $preHeadsOnly && $snapshot !== null ? PreBudgetSource::openHeads($snapshot) : null;
        $orderIds = array_values(array_filter(array_column($data['jobs'], 'os_order_id')));
        $orders = $orderIds === [] ? collect() : Contracts::orders($this->caller()->auditUserId(), $this->viewAll())->whereKey($orderIds)->get(['id', 'buyer_id', 'values'])->keyBy('id');
        $jobs = [];
        $seen = [];
        foreach ($data['jobs'] as $i => $j) {
            $order = null;
            if (! empty($j['os_order_id'])) {
                $order = $orders->get($j['os_order_id']);
                if (! $order instanceof OsOrder) {
                    throw ValidationException::withMessages(["jobs.{$i}.os_order_id" => __('postbudget.v.order_gone', ['job' => $j['job_no']])]);
                }
            }
            $jobNo = trim((string) ($order ? (Contracts::list($order->values['job_no'] ?? null)[0] ?? $j['job_no']) : $j['job_no']));
            $key = mb_strtoupper($jobNo);
            $heads = [];
            foreach (Heads::MANUAL as $h) {
                $v = $j['heads'][$h] ?? null;
                $heads[$h] = ($v === null || $v === '') ? null : round((float) $v, 4);
            }
            $preKeys = array_values(array_unique(array_filter([...($j['pre_keys'] ?? []), $j['pre_key'] ?? null])));
            // Only rows of this budget's pre-budget; a Job No the pre-budget gives a style is that style's (step 5b).
            $preKeys = array_values(array_filter($preKeys, fn ($k) => isset($snapshot['jobs'][$k])));
            foreach ($preKeys as $k) {
                $given = $snapshot['jobs'][$k]['job_no'] ?? null;
                if ($given !== null && ! in_array(Contracts::jobKey($jobNo), array_map(fn ($x) => Contracts::jobKey(trim($x)), explode(',', (string) $given)), true)) {
                    throw ValidationException::withMessages(["jobs.{$i}.job_no" => __('postbudget.v.job_from_pre', ['style' => $snapshot['jobs'][$k]['style'] ?? $k, 'job' => $given])]);
                }
                // One style on several jobs is allowed (user, 2026-12-23: a style split over jobs); each job keeps its part.
            }
            $styles = array_values(array_filter(array_map(fn ($x) => $this->text($x), $j['styles'] ?? [$j['style'] ?? null])));
            // A head the pre-budget has nothing on for this style takes no value (user, 2026-12-23). Not on a revise (it follows the pre-budget).
            if ($open !== null && $preKeys !== []) {
                $can = array_unique(array_merge(...array_map(fn ($k) => $open[$k] ?? [], $preKeys)));
                foreach (Heads::MANUAL as $h) {
                    if ($heads[$h] !== null && abs($heads[$h]) >= 0.005 && ! in_array($h, $can, true)) {
                        throw ValidationException::withMessages(["jobs.{$i}.heads.{$h}" => __('postbudget.v.head_not_in_pre', ['row' => $i + 1, 'head' => __("postbudget.heads.{$h}"), 'style' => implode(', ', $styles)])]);
                    }
                }
            }
            // Each row as typed, a style each (user, 2026-12-23: which style has how much stays to be seen).
            $styleRow = ['style' => $styles === [] ? null : mb_substr(implode(', ', $styles), 0, 255), 'styles' => $styles, 'pre_keys' => $preKeys,
                'qty' => round((float) ($j['qty'] ?? 0), 3), 'fob_value' => round((float) ($j['fob_value'] ?? 0), 4), 'heads' => $heads];
            if (isset($seen[$key])) {
                // The same Job No on several rows (one job, several styles — user, 2026-12-07): one job, everything added up.
                $m = &$jobs[$seen[$key]];
                if ($order && $m['os_order_id'] && $m['os_order_id'] !== $order->id) {
                    throw ValidationException::withMessages(["jobs.{$i}.job_no" => __('postbudget.v.job_twice', ['job' => $jobNo])]);
                }
                $m['os_order_id'] ??= $order?->id;
                $m['buyer_id'] ??= $order?->buyer_id;
                $m['styles'] = array_values(array_unique([...$m['styles'], ...$styles]));
                $m['pre_keys'] = array_values(array_unique([...$m['pre_keys'], ...$preKeys]));
                $m['rows'][] = $styleRow;
                $m['qty'] = round($m['qty'] + (float) ($j['qty'] ?? 0), 3);
                $m['fob_value'] = round($m['fob_value'] + (float) ($j['fob_value'] ?? 0), 4);
                foreach (Heads::MANUAL as $h) {
                    $m['heads'][$h] = $m['heads'][$h] === null && $heads[$h] === null ? null : round((float) $m['heads'][$h] + (float) $heads[$h], 4);
                }
                unset($m);

                continue;
            }
            $seen[$key] = count($jobs);
            $jobs[] = [
                'os_order_id' => $order?->id, 'buyer_id' => $order?->buyer_id, 'job_no' => $jobNo, 'styles' => $styles, 'pre_keys' => $preKeys,
                'qty' => round((float) ($j['qty'] ?? 0), 3), 'fob_value' => round((float) ($j['fob_value'] ?? 0), 4), 'heads' => $heads, 'rows' => [$styleRow],
            ];
        }
        foreach ($jobs as &$jj) {
            // `style` keeps the styles joined, for every screen that shows a job's style.
            $jj['style'] = $jj['styles'] === [] ? null : mb_substr(implode(', ', $jj['styles']), 0, 255);
            // One row holding several pre-budget styles (a job saved before 2026-12-23, or a revise): split by the pre-budget's figures.
            if (count($jj['rows']) === 1 && count($jj['rows'][0]['pre_keys']) > 1 && $snapshot !== null) {
                $split = StyleRows::split($jj, $jj['rows'][0]['pre_keys'], $snapshot['jobs'] ?? []);
                if (count($split) > 1) {
                    $jj['rows'] = $split;
                }
            }
        }
        unset($jj);
        $buyerIds = array_values(array_unique(array_filter(array_column($jobs, 'buyer_id'))));
        if (count($buyerIds) > 1) {
            throw ValidationException::withMessages(['jobs' => __('postbudget.v.one_buyer')]);
        }
        $buyerId = $buyerIds[0] ?? ($data['buyer_id'] ?? null) ?? $b?->buyer_id;
        $scope = $this->buyerScope();
        $buyer = $buyerId ? Buyer::query()->find($buyerId) : null;
        if (! $buyer) {
            throw ValidationException::withMessages(['buyer_id' => __('postbudget.v.buyer_needed')]);
        }
        if ($scope !== null && ! in_array($buyer->id, $scope, true)) {
            throw ValidationException::withMessages(['buyer_id' => __('postbudget.v.buyer_scope')]);
        }

        return [$buyer, $jobs];
    }

    /** A job is in one open budget at a time. @param  list<array<string, mixed>>  $jobs */
    private function assertFree(array $jobs, ?string $exceptBudgetId): void
    {
        $taken = Contracts::takenJobs(array_column($jobs, 'job_no'), $exceptBudgetId);
        foreach ($jobs as $i => $j) {
            if ($in = $taken[mb_strtoupper($j['job_no'])] ?? null) {
                throw ValidationException::withMessages(["jobs.{$i}.job_no" => __('postbudget.v.job_taken', ['job' => $j['job_no'], 'budget' => $in])]);
            }
        }
    }

    /**
     * The budget's jobs and manual head lines made as sent: jobs left out go
     * (with their lines), new ones come, the rest change; a blank head has no
     * line. Accessories lines (the import's) are kept as they are.
     *
     * @param  list<array<string, mixed>>  $jobs
     * @return array<string, array{0: mixed, 1: mixed}> the changes, for the log
     */
    private function syncJobs(PsbBudget $b, array $jobs): array
    {
        $changes = [];
        $issued = $this->issuedByLine($b);
        $existing = $b->jobs()->with('lines')->get()->keyBy(fn (PsbBudgetJob $j) => mb_strtoupper($j->job_no));
        $keep = [];
        foreach ($jobs as $order => $j) {
            $key = mb_strtoupper($j['job_no']);
            $keep[$key] = true;
            $row = $existing->get($key);
            $fields = ['os_order_id' => $j['os_order_id'], 'job_no' => $j['job_no'], 'style' => $j['style'], 'styles' => $j['styles'] ?: null, 'pre_keys' => $j['pre_keys'] ?: null,
                'style_rows' => count($j['rows'] ?? []) > 1 ? $j['rows'] : null, 'qty' => $j['qty'], 'fob_value' => $j['fob_value'], 'sort_order' => $order];
            if (! $row) {
                $row = PsbBudgetJob::query()->create(['budget_id' => $b->id] + $fields);
                $row->setRelation('lines', collect());
                $changes["{$j['job_no']}"] = [null, __('postbudget.log.job_added')];
            } else {
                foreach (['style', 'qty', 'fob_value'] as $f) {
                    if ((string) ($row->{$f} ?? '') !== (string) ($fields[$f] ?? '') && ! (is_numeric($row->{$f}) && is_numeric($fields[$f]) && abs((float) $row->{$f} - (float) $fields[$f]) < 0.00005)) {
                        $changes["{$j['job_no']} {$f}"] = [$row->{$f}, $fields[$f]];
                    }
                }
                $row->fill($fields)->save();
            }
            $lines = $row->lines->where('head', '<>', Heads::ACC)->keyBy('head');
            foreach (Heads::MANUAL as $h) {
                $new = $j['heads'][$h];
                $line = $lines->get($h);
                $old = $line?->usd;
                if ($new === null) {
                    if ($line && ($issued[$line->id] ?? 0) > 0) {
                        // A head already issued against keeps its line (its USD may be changed, even below what is issued).
                        throw ValidationException::withMessages(['jobs' => __('postbudget.v.head_issued', ['job' => $j['job_no'], 'head' => __("postbudget.heads.{$h}")])]);
                    }
                    if ($line) {
                        $line->delete();
                        $changes["{$j['job_no']} {$h}"] = [$old, null];
                    }

                    continue;
                }
                if ($line) {
                    if (abs($line->usd - $new) >= 0.00005) {
                        $changes["{$j['job_no']} {$h}"] = [$old, $new];
                        $line->forceFill(['usd' => $new])->save();
                    }
                } else {
                    PsbBudgetLine::query()->create(['budget_id' => $b->id, 'budget_job_id' => $row->id, 'head' => $h, 'usd' => $new, 'sort_order' => array_search($h, Heads::MANUAL, true)]);
                    $changes["{$j['job_no']} {$h}"] = [null, $new];
                }
            }
        }
        foreach ($existing as $key => $row) {
            if (! isset($keep[$key])) {
                if ($row->lines->contains(fn (PsbBudgetLine $l) => ($issued[$l->id] ?? 0) > 0)) {
                    throw ValidationException::withMessages(['jobs' => __('postbudget.v.job_issued', ['job' => $row->job_no])]);
                }
                $changes["{$row->job_no}"] = [__('postbudget.log.job_removed'), null];
                $row->delete();
            }
        }

        return $changes;
    }

    private function text(mixed $v): ?string
    {
        $s = trim((string) ($v ?? ''));

        return $s === '' ? null : $s;
    }
}
