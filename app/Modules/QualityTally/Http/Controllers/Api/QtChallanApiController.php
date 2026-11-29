<?php

declare(strict_types=1);

namespace App\Modules\QualityTally\Http\Controllers\Api;

use App\Modules\QualityTally\Http\Controllers\Concerns\GuardsSections;
use App\Modules\QualityTally\Models\QtCutBundle;
use App\Modules\QualityTally\Models\QtCutChallan;
use App\Modules\QualityTally\Models\QtJob;
use App\Modules\QualityTally\Support\QtBook;
use App\Modules\QualityTally\Support\QtFlow;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Quality Tally → Cutting → Cutting Challan (user, 2026-11-28: "কাটিং ওয়ায়েজ
 * কোয়ান্টিটি ফুল ফিল এন্টি করে চালান করতে হবে, তারপর সুইং শুরু করতে পারবে").
 * A job whose bundles cover the order, every part passed (a rejected part
 * replaced), goes to sewing on one challan; until then sewing cannot be given it.
 * The sewing line is not picked on the challan (user, 2026-11-29: the sewing
 * manager sets it): the challan shows the lines its job has a sewing target
 * on, or "set by the sewing manager"; a line stored on an older challan is
 * shown only when no target names one.
 */
class QtChallanApiController extends ApiController
{
    use GuardsSections;

    /** Jobs ready to send, jobs still at cutting (how far), and the challans made. */
    public function index(Request $request): JsonResponse
    {
        $this->allowView('CUTTING');
        $q = $request->validate(['search' => ['nullable', 'string', 'max:60']]);
        $c = $this->caller()->companyId;
        $jobs = QtJob::query()->where('status', 'OPEN')->orderBy('job_no')->get();
        $progress = QtFlow::progress($c, $jobs->pluck('id')->all());
        $ready = [];
        $waiting = [];
        foreach ($jobs as $j) {
            $stage = QtFlow::stage($progress[$j->id], (int) $j->order_qty);
            if ($stage['challan'] !== null || $stage['challan_done']) {
                continue;
            }
            $row = $this->job($j) + ['bundles' => $stage['bundles'], 'bundles_done' => $stage['bundles_done'], 'bundled' => $stage['bundled'], 'pieces' => $progress[$j->id]['pieces']];
            if ($stage['cutting_done']) {
                $ready[] = $row;
            } elseif ($stage['bundles'] > 0) {
                $waiting[] = $row + ['why' => QtFlow::blockedReason($stage, 'SEWING')];
            }
        }

        $lines = QtBook::lines($c, 'SEWING');
        $made = QtCutChallan::query()->orderByDesc('challan_date')->orderByDesc('challan_no')->limit(200)->get();
        $byJob = QtJob::query()->whereIn('id', $made->pluck('job_id'))->get()->keyBy('id');
        $users = DB::table('users')->whereIn('id', $made->pluck('created_by')->filter()->unique())->pluck('name', 'id');
        $search = mb_strtolower(trim((string) ($q['search'] ?? '')));
        $targeted = $this->sewingLines($c, $made->pluck('job_id')->all());
        $sewing = DB::table('qt_entries')->where('company_id', $c)->where('section', 'SEWING')->whereIn('job_id', $made->pluck('job_id'))->distinct()->pluck('job_id')->flip();

        $challans = $made->map(fn (QtCutChallan $ch) => [
            'id' => $ch->id, 'challan_no' => $ch->challan_no, 'challan_date' => $ch->challan_date->toDateString(), 'qty' => $ch->qty, 'bundles' => $ch->bundles,
            'line' => $targeted[$ch->job_id] ?? QtBook::label($lines->get((string) $ch->line_id)), 'remarks' => $ch->remarks,
            'by' => $users[$ch->created_by] ?? null, 'at' => $ch->created_at?->toIso8601String(),
            'cancellable' => ! $sewing->has($ch->job_id),
        ] + ($byJob->has($ch->job_id) ? $this->job($byJob[$ch->job_id]) : []))
            ->filter(fn ($r) => $search === '' || str_contains(mb_strtolower(implode(' ', [$r['challan_no'], $r['job_no'] ?? '', $r['style'] ?? '', $r['buyer'] ?? ''])), $search))
            ->values();

        return ApiResponse::ok([
            'ready' => $ready, 'waiting' => $waiting, 'challans' => $challans,
            'today' => QtBook::today(),
        ]);
    }

    /** One challan with its bundles, size by size — what is printed and handed to sewing. */
    public function show(string $no): JsonResponse
    {
        $this->allowView('CUTTING');
        $ch = QtCutChallan::query()->where('challan_no', $no)->firstOrFail();
        $job = QtJob::query()->findOrFail($ch->job_id);
        $bundles = QtCutBundle::query()->where('job_id', $job->id)->orderBy('size')->orderBy('bundle_no')->get();
        $panels = DB::table('qt_panels')->whereIn('id', $bundles->pluck('panel_id')->filter()->unique())->pluck('name', 'id');
        $line = $this->sewingLines($ch->company_id, [$job->id])[$job->id]
            ?? QtBook::label($ch->line_id ? QtBook::lines($ch->company_id, 'SEWING')->get($ch->line_id) : null);

        return ApiResponse::ok([
            'id' => $ch->id, 'challan_no' => $ch->challan_no, 'challan_date' => $ch->challan_date->toDateString(), 'qty' => $ch->qty, 'bundles' => $ch->bundles,
            'line' => $line, 'remarks' => $ch->remarks, 'by' => DB::table('users')->where('id', $ch->created_by)->value('name'),
            'rows' => $bundles->map(fn (QtCutBundle $b) => [
                'bundle_no' => $b->bundle_no, 'size' => $b->size, 'panel' => $b->panel_id ? ($panels[$b->panel_id] ?? null) : null,
                'serial' => $b->serial_from !== null ? $b->serial_from.'–'.$b->serial_to : null, 'qty' => $b->qty, 'cutting_no' => $b->cutting_no ?: null,
            ])->values(),
        ] + $this->job($job));
    }

    /** Sends a job to sewing: only once its bundles cover the order and every part has passed. */
    public function store(Request $request): JsonResponse
    {
        $this->allowManage('CUTTING');
        $c = $this->caller()->companyId;
        $d = $request->validate([
            'job_id' => ['required', 'string', 'size:26'],
            'challan_date' => ['nullable', 'date'],
            'remarks' => ['nullable', 'string', 'max:255'],
        ], [], __('qtally.attrs'));
        $job = QtJob::query()->find($d['job_id']);
        if ($job === null || $job->status !== 'OPEN') {
            throw ValidationException::withMessages(['job_id' => __('qtally.v.job_open')]);
        }

        $challan = DB::transaction(function () use ($c, $d, $job) {
            // One at a time per job: the row is locked while it is checked and numbered.
            QtJob::query()->whereKey($job->id)->lockForUpdate()->first();
            if (QtCutChallan::query()->where('job_id', $job->id)->exists()) {
                throw ValidationException::withMessages(['job_id' => __('qtally.challan.exists')]);
            }
            $p = QtFlow::progress($c, [$job->id])[$job->id];
            $stage = QtFlow::stage($p, (int) $job->order_qty);
            if (! $stage['cutting_done']) {
                throw ValidationException::withMessages(['job_id' => QtFlow::blockedReason($stage, 'SEWING')]);
            }
            $date = $d['challan_date'] ?? QtBook::today();

            return QtCutChallan::query()->create([
                'challan_no' => $this->nextNo($date), 'job_id' => $job->id, 'line_id' => null, 'challan_date' => $date,
                'qty' => $stage['bundled'], 'bundles' => $stage['bundles'], 'remarks' => trim((string) ($d['remarks'] ?? '')) ?: null,
                'created_by' => $this->caller()->auditUserId(),
            ]);
        });

        return ApiResponse::created(['id' => $challan->id, 'challan_no' => $challan->challan_no]);
    }

    /** Takes a challan back — only while sewing has not tapped the job. */
    public function destroy(string $id): JsonResponse
    {
        $this->allowManage('CUTTING');
        $ch = QtCutChallan::query()->findOrFail($id);
        if (DB::table('qt_entries')->where('company_id', $ch->company_id)->where('section', 'SEWING')->where('job_id', $ch->job_id)->exists()) {
            throw ValidationException::withMessages(['id' => __('qtally.challan.sewing_started')]);
        }
        $ch->delete();

        return ApiResponse::ok(['id' => $id]);
    }

    /** CC-2611-0001: the month of the challan date and a serial within it. */
    private function nextNo(string $date): string
    {
        $prefix = 'CC-'.substr(str_replace('-', '', $date), 2, 4).'-';
        $last = QtCutChallan::query()->where('challan_no', 'like', $prefix.'%')->orderByDesc('challan_no')->value('challan_no');

        return $prefix.str_pad((string) ((int) substr((string) $last, -4) + 1), 4, '0', STR_PAD_LEFT);
    }

    /**
     * The sewing lines the manager has given each job a target on, by name.
     *
     * @param  list<string>  $jobIds
     * @return array<string, string>
     */
    private function sewingLines(string $companyId, array $jobIds): array
    {
        if ($jobIds === []) {
            return [];
        }
        $lines = QtBook::lines($companyId, 'SEWING');
        $out = [];
        DB::table('qt_line_targets')->where('company_id', $companyId)->where('section', 'SEWING')->whereIn('job_id', array_values(array_unique($jobIds)))
            ->select('job_id', 'line_id')->distinct()->get()
            ->each(function ($t) use ($lines, &$out): void {
                $label = QtBook::label($lines->get((string) $t->line_id));
                if ($label !== null && ! in_array($label, $out[$t->job_id] ?? [], true)) {
                    $out[$t->job_id][] = $label;
                }
            });

        return array_map(function (array $names): string {
            sort($names, SORT_NATURAL);

            return implode(', ', $names);
        }, $out);
    }

    /** @return array<string, mixed> */
    private function job(QtJob $j): array
    {
        return ['job_id' => $j->id, 'job_no' => $j->job_no, 'buyer' => $j->buyer_name, 'style' => $j->style, 'color' => $j->color ?: null, 'po_no' => $j->po_no ?: null, 'order_qty' => (int) $j->order_qty];
    }
}
