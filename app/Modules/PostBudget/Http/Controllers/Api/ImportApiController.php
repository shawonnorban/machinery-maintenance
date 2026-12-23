<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Http\Controllers\Api;

use App\Modules\MaterialProcurement\Models\MaterialSupplier;
use App\Modules\PostBudget\Http\Controllers\Api\Concerns\FindsBudgets;
use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PostBudget\Models\PsbBudgetJob;
use App\Modules\PostBudget\Models\PsbBudgetLine;
use App\Modules\PostBudget\Models\PsbImportMap;
use App\Modules\PostBudget\Models\PsbIssue;
use App\Modules\PostBudget\Models\PsbIssueLine;
use App\Modules\PostBudget\Support\AccSheet;
use App\Modules\PostBudget\Support\Contracts;
use App\Modules\PostBudget\Support\Heads;
use App\Modules\PostBudget\Support\StatementSheet;
use App\Modules\PreBudget\Models\PbAccessoryItem;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Post-Budget → Accessories Import (AnnotechERP 41, step 2): the
 * merchandiser's accessories cost sheet into a budget. Upload the workbook
 * (kept for a day under a token), pick the sheet, see each column's field —
 * matched by its heading, changed by the user and remembered for the company
 * —, each job of the sheet against the budget's jobs, every item with its
 * USD and what was already issued on the sheet's PI columns, and the sheet's
 * own Grand Total beside ours; then Import. A job's accessories lines are
 * replaced as a whole, with their earlier (imported) issues; a job with an
 * issue made in the app is refused. Items and suppliers not in the masters
 * are added when asked.
 */
class ImportApiController extends ApiController
{
    use FindsBudgets;

    private const DIR = 'psb-imports';

    /** Upload: the workbook kept under a token, and its sheets. */
    public function upload(Request $request): JsonResponse
    {
        $this->allowEither('postbudget.create', 'postbudget.update');
        $request->validate(['file' => ['required', 'file', 'max:40960']]);
        $file = $request->file('file');
        if (strtolower((string) $file->getClientOriginalExtension()) !== 'xlsx') {
            throw ValidationException::withMessages(['file' => __('postbudget.import.v.xlsx')]);
        }
        $dir = self::DIR.'/'.$this->caller()->companyId;
        $disk = Storage::disk('local');
        foreach ($disk->files($dir) as $old) {
            if ($disk->lastModified($old) < now()->subDay()->getTimestamp()) {
                $disk->delete($old);
            }
        }
        $token = strtolower((string) Str::ulid());
        $disk->putFileAs($dir, $file, "{$token}.xlsx");
        try {
            $sheets = AccSheet::sheets($disk->path("{$dir}/{$token}.xlsx"));
        } catch (\Throwable) {
            $disk->delete("{$dir}/{$token}.xlsx");
            throw ValidationException::withMessages(['file' => __('postbudget.import.v.unreadable')]);
        }

        return ApiResponse::ok(['token' => $token, 'file_name' => $file->getClientOriginalName(), 'sheets' => $sheets]);
    }

    /** Preview: the sheet read as it would be imported, against the budget. */
    public function preview(Request $request, string $no): JsonResponse
    {
        $this->allowEither('postbudget.create', 'postbudget.update');
        $b = $this->find($no);
        $data = $this->input($request);

        return ApiResponse::ok($this->plan($b, $data));
    }

    /** Import: the sheet's accessories into the budget's jobs (as the preview showed). */
    public function commit(Request $request, string $no): JsonResponse
    {
        $this->allow('postbudget.update');
        $b = $this->find($no);
        if (! $b->editable()) {
            throw ValidationException::withMessages(['budget' => __('postbudget.v.locked')]);
        }
        $data = $this->input($request, true);
        if ((int) $data['version'] !== $b->version) {
            return ApiResponse::error(\App\Shared\Http\Api\ErrorCode::CONFLICT, __('postbudget.v.conflict'), status: 409);
        }
        $plan = $this->plan($b, $data);
        $options = $data['options'] ?? [];
        $by = $this->caller()->auditUserId();
        $jobs = array_values(array_filter($plan['jobs'], fn ($j) => $j['target'] !== 'SKIP'));
        if ($jobs === []) {
            throw ValidationException::withMessages(['assign' => __('postbudget.import.v.nothing')]);
        }
        foreach ($jobs as $j) {
            if ($j['blocked']) {
                throw ValidationException::withMessages(['assign' => __('postbudget.import.v.'.$j['blocked'], ['job' => $j['label']])]);
            }
        }

        $result = DB::transaction(function () use ($b, $data, $plan, $jobs, $options, $by): array {
            DB::table('companies')->where('id', $this->caller()->companyId)->lockForUpdate()->value('id');
            $items = $this->itemIndex();
            $suppliers = $this->supplierIndex();
            $existing = $b->jobs()->get()->keyBy(fn (PsbBudgetJob $j) => Contracts::jobKey($j->job_no));
            $lineCount = 0;
            $usd = 0.0;
            $byRef = [];
            $added = [];
            $cleared = []; // a job filled from two sheets (2026-12-23): its old lines go once, both sheets' lines stay
            foreach ($jobs as $j) {
                $target = Contracts::jobKey($j['target'] === 'NEW' ? (string) $j['job_no'] : $j['target']);
                $job = $existing->get($target);
                if (! $job) {
                    if (Contracts::takenJobs([$j['job_no']], $b->id) !== []) {
                        throw ValidationException::withMessages(['assign' => __('postbudget.import.v.taken', ['job' => $j['job_no']])]);
                    }
                    $order = Contracts::orders($this->caller()->auditUserId(), $this->viewAll())
                        ->whereRaw("upper(\"values\"->>'job_no') like ?", ['%'.mb_strtoupper((string) $j['job_no']).'%'])->get(['id', 'values'])
                        ->first(fn ($o) => in_array(mb_strtoupper((string) $j['job_no']), array_map('mb_strtoupper', Contracts::list($o->values['job_no'] ?? null)), true));
                    $job = PsbBudgetJob::query()->create([
                        'budget_id' => $b->id, 'os_order_id' => $order?->id, 'job_no' => $j['job_no'], 'style' => $j['style'],
                        'qty' => round((float) ($j['order_qty'] ?? 0), 3), 'fob_value' => round((float) ($j['fob_value'] ?? 0), 4), 'sort_order' => $existing->count() + count($added),
                    ]);
                    $existing->put($target, $job);
                    $added[] = $job->job_no;
                }
                // The job's accessories, replaced as a whole (with their imported issues).
                if (! isset($cleared[$job->id])) {
                    $old = PsbBudgetLine::query()->where('budget_job_id', $job->id)->where('head', Heads::ACC)->pluck('id');
                    if ($old->isNotEmpty()) {
                        PsbBudgetLine::query()->whereKey($old)->delete();
                    }
                    $cleared[$job->id] = 0;
                }
                foreach ($j['items'] as $it) {
                    $n = $cleared[$job->id]++;
                    $itemId = $items[AccSheet::squash($it['item'])] ?? null;
                    if (! $itemId && ! empty($options['create_items'])) {
                        $itemId = $this->newItem($it, $by);
                        $items[AccSheet::squash($it['item'])] = $itemId;
                    }
                    $supplierId = $it['supplier'] !== null ? ($suppliers[self::supplierKey($it['supplier'])] ?? null) : null;
                    if (! $supplierId && $it['supplier'] !== null && ! empty($options['create_suppliers'])) {
                        $supplierId = $this->newSupplier($it['supplier'], $by);
                        $suppliers[self::supplierKey($it['supplier'])] = $supplierId;
                    }
                    $line = PsbBudgetLine::query()->create([
                        'budget_id' => $b->id, 'budget_job_id' => $job->id, 'head' => Heads::ACC, 'accessory_item_id' => $itemId, 'item_name' => mb_substr($it['item'], 0, 255),
                        'supplier_id' => $supplierId, 'usd' => round((float) ($it['usd'] ?? 0), 4), 'sort_order' => $n,
                        'info' => array_filter([
                            'detail' => $it['detail'], 'supplier_name' => $it['supplier'], 'nominated' => $it['nominated'], 'unit' => $it['unit'], 'consumption' => $it['consumption'] ?? null, 'rate' => $it['rate'],
                            'cost_pc' => $it['cost_pc'], 'cost_dz' => $it['cost_dz'], 'acc_pct' => $it['acc_pct'], 'remarks' => $it['remarks'],
                            'sheet' => $j['sheet'], 'row' => $it['row'], 'worked_out' => $it['worked_out'] ?: null,
                        ], fn ($v) => $v !== null && $v !== ''),
                    ]);
                    $lineCount++;
                    $usd += (float) ($it['usd'] ?? 0);
                    if (! empty($options['issues'])) {
                        foreach ($it['issues'] as $iss) {
                            $byRef[$iss['ref']]['lines'][] = [$line->id, $iss['usd']];
                            $byRef[$iss['ref']]['suppliers'][$supplierId ?? ('name:'.($it['supplier'] ?? ''))] = [$supplierId, $it['supplier']];
                        }
                    }
                }
            }
            // Earlier imports' issues left with no line go.
            PsbIssue::query()->where('source', PsbIssue::IMPORT)->where('contract_no', $b->contract_no)->whereDoesntHave('lines')->delete();

            $issued = 0.0;
            $sheetNames = implode(', ', array_values(array_unique(array_column($jobs, 'sheet'))));
            $seq = (int) PsbIssue::query()->max('issue_seq');
            foreach ($byRef as $ref => $g) {
                $one = count($g['suppliers']) === 1 ? array_values($g['suppliers'])[0] : [null, null];
                $issue = PsbIssue::query()->create([
                    'issue_no' => sprintf('ISS-%06d', ++$seq), 'issue_seq' => $seq, 'contract_no' => $b->contract_no, 'budget_id' => $b->id,
                    'issue_date' => now('Asia/Dhaka')->toDateString(), 'supplier_id' => $one[0], 'supplier_name' => $one[1], 'ref_no' => mb_substr((string) $ref, 0, 120),
                    'source' => PsbIssue::IMPORT, 'remarks' => mb_substr(__('postbudget.import.issue_note', ['sheet' => $sheetNames]), 0, 500), 'issued_by' => $by,
                ]);
                foreach ($g['lines'] as [$lineId, $v]) {
                    PsbIssueLine::query()->create(['issue_id' => $issue->id, 'budget_line_id' => $lineId, 'usd' => $v]);
                    $issued += $v;
                }
            }
            foreach ($plan['files'] as $i => $f) {
                $this->remember($f['headings'], $data['maps'][$i] ?? []);
            }
            $b->forceFill(['version' => $b->version + 1, 'updated_by' => $by])->save();
            $this->log($b, 'IMPORT', array_filter([
                'sheet' => [null, mb_substr($sheetNames, 0, 250)], 'acc_lines' => [null, $lineCount], 'acc_usd' => [null, round($usd, 2)],
                'issues' => $byRef ? [null, count($byRef).' / '.round($issued, 2)] : null, 'jobs_added' => $added ? [null, implode(', ', $added)] : null,
            ]), $by);

            return ['lines' => $lineCount, 'usd' => round($usd, 2), 'issues' => count($byRef), 'issued' => round($issued, 2), 'jobs_added' => $added];
        });

        StatementSheet::touch($b);

        return ApiResponse::ok($result + ['version' => $b->fresh()->version]);
    }

    /**
     * Delete the accessories (user, 2026-12-23): a job's, or the whole
     * budget's, lines with the issues the import brought (the PI columns). A
     * job with an issue made in the app keeps its lines.
     */
    public function clear(Request $request, string $no): JsonResponse
    {
        $this->allow('postbudget.update');
        $b = $this->find($no);
        if (! $b->editable()) {
            throw ValidationException::withMessages(['budget' => __('postbudget.v.locked')]);
        }
        $data = $request->validate(['version' => ['required', 'integer'], 'job_no' => ['nullable', 'string', 'max:60']]);
        if ((int) $data['version'] !== $b->version) {
            return ApiResponse::error(\App\Shared\Http\Api\ErrorCode::CONFLICT, __('postbudget.v.conflict'), status: 409);
        }
        $by = $this->caller()->auditUserId();
        $result = DB::transaction(function () use ($b, $data, $by): array {
            DB::table('companies')->where('id', $this->caller()->companyId)->lockForUpdate()->value('id');
            $jobs = $b->jobs()->get();
            if (! empty($data['job_no'])) {
                $jobs = $jobs->filter(fn (PsbBudgetJob $j) => Contracts::jobKey($j->job_no) === Contracts::jobKey($data['job_no']))->values();
                if ($jobs->isEmpty()) {
                    throw ValidationException::withMessages(['job_no' => __('postbudget.v.acc_job_gone', ['job' => $data['job_no']])]);
                }
            }
            $manual = $this->manualJobs($b);
            $kept = $jobs->filter(fn (PsbBudgetJob $j) => isset($manual[$j->id]));
            if ($kept->isNotEmpty() && ! empty($data['job_no'])) {
                throw ValidationException::withMessages(['job_no' => __('postbudget.import.v.issued', ['job' => $kept->first()->job_no])]);
            }
            $lines = PsbBudgetLine::query()->where('budget_id', $b->id)->where('head', Heads::ACC)
                ->whereIn('budget_job_id', $jobs->reject(fn (PsbBudgetJob $j) => isset($manual[$j->id]))->pluck('id'))->get(['id', 'budget_job_id', 'usd']);
            if ($lines->isEmpty()) {
                throw ValidationException::withMessages(['job_no' => __('postbudget.acc.none_to_delete')]);
            }
            $usd = (float) $lines->sum('usd');
            PsbBudgetLine::query()->whereKey($lines->pluck('id'))->delete();
            PsbIssue::query()->where('source', PsbIssue::IMPORT)->where('contract_no', $b->contract_no)->whereDoesntHave('lines')->delete();
            $b->forceFill(['version' => $b->version + 1, 'updated_by' => $by])->save();
            $names = $jobs->whereIn('id', $lines->pluck('budget_job_id')->unique())->pluck('job_no')->implode(', ');
            $this->log($b, 'ACC_CLEAR', ['ACC '.mb_substr($names, 0, 200) => [count($lines).' / '.number_format($usd, 2, '.', ''), null]], $by);

            return ['lines' => count($lines), 'usd' => round($usd, 2), 'kept' => $kept->pluck('job_no')->values()->all()];
        });
        StatementSheet::touch($b);

        return ApiResponse::ok($result + ['version' => $b->fresh()->version]);
    }

    /** Jobs whose accessories carry an issue made in the app (not imported): never replaced or deleted. */
    private function manualJobs(PsbBudget $b): \Illuminate\Support\Collection
    {
        return PsbIssueLine::query()->join('psb_issues as i', 'i.id', '=', 'psb_issue_lines.issue_id')->join('psb_budget_lines as l', 'l.id', '=', 'psb_issue_lines.budget_line_id')
            ->where('l.budget_id', $b->id)->where('l.head', Heads::ACC)->where('i.source', PsbIssue::MANUAL)->whereNull('i.cancelled_at')
            ->distinct()->pluck('l.budget_job_id')->flip();
    }

    /* ── reading the sheet against the budget ─────────────────────── */

    /** @return array<string, mixed> */
    private function input(Request $request, bool $commit = false): array
    {
        $rules = [
            'token' => ['required', 'string', 'regex:/^[0-9a-z]{26}$/'], 'sheet' => ['required_without:sheets', 'string', 'max:100'],
            // Several sheets at once (user, 2026-12-23); maps[i] = the column choices of sheets[i].
            'sheets' => ['nullable', 'array', 'min:1', 'max:30'], 'sheets.*' => ['string', 'max:100', 'distinct'],
            'maps' => ['nullable', 'array'], 'maps.*' => ['nullable', 'array'], 'maps.*.*' => ['string', Rule::in([...AccSheet::FIELDS, AccSheet::IGNORE])],
            'map' => ['nullable', 'array'], 'map.*' => ['string', Rule::in([...AccSheet::FIELDS, AccSheet::IGNORE])],
            'assign' => ['nullable', 'array'], 'assign.*' => ['string', 'max:60'],
        ];
        if ($commit) {
            $rules += ['version' => ['required', 'integer'], 'options' => ['nullable', 'array'], 'options.create_items' => ['boolean'], 'options.create_suppliers' => ['boolean'], 'options.issues' => ['boolean']];
        }
        $data = $request->validate($rules);
        $data['sheets'] = array_values($data['sheets'] ?? [$data['sheet']]);
        $maps = [];
        foreach ($data['sheets'] as $i => $name) {
            $maps[$i] = $data['maps'][$i] ?? ($data['map'] ?? []);
            foreach (array_keys($maps[$i]) as $col) {
                if (! preg_match('/^[A-Z]{1,3}$/', (string) $col)) {
                    throw ValidationException::withMessages(['map' => 'Bad column.']);
                }
            }
        }
        $data['maps'] = $maps;

        return $data;
    }

    private function path(string $token): string
    {
        $file = self::DIR.'/'.$this->caller()->companyId."/{$token}.xlsx";
        if (! Storage::disk('local')->exists($file)) {
            throw ValidationException::withMessages(['token' => __('postbudget.import.v.expired')]);
        }

        return Storage::disk('local')->path($file);
    }

    /**
     * The sheet read, each job matched to the budget (its own number, else a
     * new job, else left out — as the user assigned), each item checked
     * against the masters, and the sums against the sheet's own.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function plan(PsbBudget $b, array $data): array
    {
        $remembered = PsbImportMap::query()->pluck('field', 'heading')->all();
        $path = $this->path($data['token']);
        $many = count($data['sheets']) > 1;
        $reads = [];
        foreach ($data['sheets'] as $i => $name) {
            try {
                $reads[$i] = AccSheet::read($path, $name, $remembered, $data['maps'][$i] ?? []);
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages(['sheet' => __('postbudget.import.v.no_sheet')]);
            }
        }
        // Jobs matched by their number as written now (NCL-26-00040 on an old sheet = 26NCL00040).
        $budgetJobs = $b->jobs()->get()->keyBy(fn (PsbBudgetJob $j) => Contracts::jobKey($j->job_no));
        $fileNos = array_values(array_filter(array_merge(...array_map(fn ($r) => array_column($r['jobs'], 'job_no'), $reads))));
        $taken = [];
        foreach (Contracts::takenJobs([...$fileNos, ...array_map(Contracts::jobKey(...), $fileNos)], $b->id) as $no => $label) {
            $taken[Contracts::jobKey($no)] = $label;
        }
        // Jobs whose accessories carry an issue made in the app (not imported): never replaced.
        $manual = $this->manualJobs($b);
        $accCount = PsbBudgetLine::query()->where('budget_id', $b->id)->where('head', Heads::ACC)->selectRaw('budget_job_id, count(*) as n')->groupBy('budget_job_id')->pluck('n', 'budget_job_id');
        $items = $this->itemIndex();
        $suppliers = $this->supplierIndex();
        $newItems = [];
        $newSuppliers = [];
        $jobs = [];
        $sumUsd = 0.0;
        $sumIssued = 0.0;
        $files = [];
        $warnings = [];
        foreach ($reads as $si => $read) {
            $sheetName = $data['sheets'][$si];
            foreach ($read['jobs'] as $j) {
                $key = ($many ? "{$si}:" : '').($j['job_no'] !== null ? Contracts::jobKey($j['job_no']) : 'ROW'.$j['row']);
                $noKey = $j['job_no'] !== null ? Contracts::jobKey($j['job_no']) : null;
                $default = $noKey !== null && $budgetJobs->has($noKey) ? $budgetJobs[$noKey]->job_no : ($noKey !== null && ! isset($taken[$noKey]) ? 'NEW' : 'SKIP');
                $target = $data['assign'][$key] ?? $default;
                if ($target !== 'NEW' && $target !== 'SKIP' && ! $budgetJobs->has(Contracts::jobKey($target))) {
                    $target = $default;
                }
                if ($target === 'NEW' && $j['job_no'] === null) {
                    $target = 'SKIP';
                }
                $targetJob = $target !== 'NEW' && $target !== 'SKIP' ? $budgetJobs[Contracts::jobKey($target)] : null;
                $blocked = null;
                if ($target === 'NEW' && isset($taken[$noKey])) {
                    $blocked = 'taken';
                } elseif ($targetJob && isset($manual[$targetJob->id])) {
                    $blocked = 'issued';
                }
                $rows = [];
                $jobUsd = 0.0;
                $jobIssued = 0.0;
                foreach ($j['items'] as $it) {
                    $issued = array_sum(array_column($it['issues'], 'usd'));
                    $known = isset($items[AccSheet::squash($it['item'])]);
                    $supKnown = $it['supplier'] === null || isset($suppliers[self::supplierKey($it['supplier'])]);
                    if (! $known) {
                        $newItems[AccSheet::squash($it['item'])] = $it['item'];
                    }
                    if (! $supKnown) {
                        $newSuppliers[self::supplierKey($it['supplier'])] = $it['supplier'];
                    }
                    $rows[] = $it + ['issued' => round($issued, 4), 'balance' => round((float) ($it['usd'] ?? 0) - $issued, 4), 'item_known' => $known, 'supplier_known' => $supKnown];
                    $jobUsd += (float) ($it['usd'] ?? 0);
                    $jobIssued += $issued;
                }
                if ($target !== 'SKIP') {
                    $sumUsd += $jobUsd;
                    $sumIssued += $jobIssued;
                }
                $jobs[] = [
                    'key' => $key, 'sheet' => $sheetName, 'label' => $j['job_no'] ?? ($j['style'] ?? __('postbudget.import.no_job')), 'job_no' => $noKey,
                    'sheet_job_no' => $j['job_no'], 'style' => $j['style'],
                    'order_qty' => $j['order_qty'], 'excess_qty' => $j['excess_qty'], 'fob_value' => $j['fob_value'], 'target' => $target, 'default' => $default,
                    'taken_in' => $noKey !== null ? ($taken[$noKey] ?? null) : null, 'blocked' => $blocked, 'replaces' => $targetJob ? (int) ($accCount[$targetJob->id] ?? 0) : 0,
                    'usd' => round($jobUsd, 4), 'issued' => round($jobIssued, 4), 'items' => $rows,
                ];
            }
            $headings = [];
            $fieldOf = array_flip($read['map']);
            foreach ($read['headings'] as $col => $text) {
                $headings[] = ['col' => $col, 'text' => $text, 'field' => $fieldOf[$col] ?? (isset($read['pi'][$col]) ? 'PI' : null)];
            }
            $files[] = ['sheet' => $sheetName, 'heading_row' => $read['heading_row'], 'headings' => $headings, 'pi' => array_values($read['pi']), 'excess_pct' => $read['excess_pct'] ?? null,
                'file_value' => $read['totals']['file_value'] ?? null, 'file_purchase' => $read['totals']['file_purchase'] ?? null, 'warnings' => $read['warnings']];
            $warnings = array_merge($warnings, $read['warnings']);
        }
        // One budget job filled from more than one sheet: both sheets' lines go in — told, so a lot is not counted twice.
        $into = [];
        foreach ($jobs as $j) {
            if ($j['target'] !== 'SKIP') {
                $into[$j['target'] === 'NEW' ? 'N:'.$j['job_no'] : Contracts::jobKey($j['target'])][] = $j['sheet'];
            }
        }
        foreach ($jobs as &$j) {
            $t = $j['target'] === 'SKIP' ? null : ($j['target'] === 'NEW' ? 'N:'.$j['job_no'] : Contracts::jobKey($j['target']));
            $j['also'] = $t !== null ? array_values(array_diff(array_unique($into[$t]), [$j['sheet']])) : [];
        }
        unset($j);
        $sumOf = fn (string $k) => collect($files)->every(fn ($f) => $f[$k] === null) ? null : round(collect($files)->sum(fn ($f) => (float) ($f[$k] ?? 0)), 2);
        $fileValue = $sumOf('file_value');
        $filePurchase = $sumOf('file_purchase');
        $allUsd = array_sum(array_column($jobs, 'usd'));
        $allIssued = array_sum(array_column($jobs, 'issued'));

        return [
            'file' => ['sheet' => $files[0]['sheet'], 'heading_row' => $files[0]['heading_row'], 'headings' => $files[0]['headings'], 'pi' => array_values(array_unique(array_merge(...array_column($files, 'pi')))), 'excess_pct' => $files[0]['excess_pct']],
            'files' => $files,
            'fields' => AccSheet::FIELDS, 'warnings' => array_values(array_unique($warnings)),
            'budget_jobs' => $budgetJobs->map(fn (PsbBudgetJob $j) => ['job_no' => $j->job_no, 'style' => $j->style])->values()->all(),
            'jobs' => $jobs,
            'totals' => [
                'usd' => round($sumUsd, 2), 'issued' => round($sumIssued, 2), 'all_usd' => round($allUsd, 2), 'all_issued' => round($allIssued, 2),
                'file_value' => $fileValue, 'file_purchase' => $filePurchase,
                'value_ok' => $fileValue === null ? null : abs($fileValue - $allUsd) < 1, 'purchase_ok' => $filePurchase === null ? null : abs($filePurchase - $allIssued) < 1,
                'items' => array_sum(array_map(fn ($j) => count($j['items']), $jobs)), 'no_value' => array_sum(array_map(fn ($j) => count(array_filter($j['items'], fn ($i) => $i['usd'] === null)), $jobs)),
            ],
            'new_items' => array_values($newItems), 'new_suppliers' => array_values($newSuppliers),
        ];
    }

    /* ── masters ─────────────────────────────────────────────────── */

    /** @return array<string, string> squashed name => accessory item id */
    private function itemIndex(): array
    {
        return PbAccessoryItem::query()->get(['id', 'name'])->mapWithKeys(fn ($i) => [AccSheet::squash($i->name) => $i->id])->all();
    }

    /** Suppliers matched ignoring case, spaces and punctuation ("Alpha Ad" = "ALPHA-AD"). */
    private static function supplierKey(string $name): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($name));
    }

    /** @return array<string, string> */
    private function supplierIndex(): array
    {
        return MaterialSupplier::query()->get(['id', 'name'])->mapWithKeys(fn ($s) => [self::supplierKey($s->name) => $s->id])->all();
    }

    /** @param  array<string, mixed>  $it */
    private function newItem(array $it, ?string $by): string
    {
        $max = PbAccessoryItem::query()->where('code', 'like', 'ACC-%')->pluck('code')->map(fn ($c) => (int) preg_replace('/\D/', '', $c))->max() ?? 0;

        return PbAccessoryItem::query()->create([
            'code' => sprintf('ACC-%04d', $max + 1), 'name' => mb_substr($it['item'], 0, 255), 'uom' => $it['unit'] ? mb_substr($it['unit'], 0, 16) : null, 'active' => true, 'created_by' => $by,
        ])->id;
    }

    private function newSupplier(string $name, ?string $by): string
    {
        $next = MaterialSupplier::query()->where('code', 'like', 'SUP-%')->pluck('code')->map(fn ($c) => (int) preg_replace('/\D/', '', $c))->max() ?? 10000;

        return MaterialSupplier::query()->create([
            'code' => 'SUP-'.max($next + 1, 10001), 'name' => mb_substr($name, 0, 255), 'supplier_type' => 'LOCAL_NON_EPZ', 'goods_service' => 'Accessories', 'active' => true, 'created_by' => $by,
        ])->id;
    }

    /**
     * The user's own column choices kept for the company: next time a sheet
     * with that heading opens matched the same way.
     *
     * @param  list<array{col: string, text: string, field: ?string}>  $headings
     * @param  array<string, string>  $chosen
     */
    private function remember(array $headings, array $chosen): void
    {
        $text = collect($headings)->pluck('text', 'col');
        foreach ($chosen as $col => $field) {
            $h = AccSheet::squash($text[$col] ?? '');
            if ($h === '') {
                continue;
            }
            PsbImportMap::query()->updateOrCreate(['heading' => mb_substr($h, 0, 255)], ['field' => $field]);
        }
    }
}
