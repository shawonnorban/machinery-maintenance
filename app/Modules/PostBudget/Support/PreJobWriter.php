<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Support;

use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PreBudget\Models\PbBudget;
use App\Modules\PreBudget\Models\PbChange;
use App\Shared\Formula\Formula;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The Job No given in the post-budget written back to its pre-budget (step
 * 5b, user 2026-12-07: "Yes, fill the Pre-Budget too"): each requisition of
 * the pre-budget whose style a post-budget job holds, and whose Job No is
 * blank, gets that job's number. Only the Job No — the approved figures stay
 * as they were. A requisition linked to an Order Summary order is left alone
 * (its Job No is the order's), and so is one with a Job No of its own; one
 * this post-budget filled before follows when the job's number changes
 * (`job_writes` remembers which). Logged on the requisition (kind EDIT,
 * "from PSB-…"), without the sheet's team notice. A style split over several
 * jobs (user, 2026-12-23) gets every one of their numbers ("26NCL00901,
 * 26NCL00911"; a requisition's Job No is a list).
 */
final class PreJobWriter
{
    public static function write(PsbBudget $b, ?string $by): int
    {
        if (! $b->pre_budget_id || ! ($pb = PbBudget::query()->find($b->pre_budget_id))) {
            return 0;
        }
        $jobOf = [];
        foreach ($b->jobs()->get(['id', 'job_no', 'pre_keys']) as $j) {
            foreach ($j->pre_keys ?? [] as $k) {
                if (str_starts_with($k, 'STYLE:') && ! in_array($j->job_no, $jobOf[$k] ?? [], true)) {
                    $jobOf[$k][] = $j->job_no;
                }
            }
        }
        if ($jobOf === []) {
            return 0;
        }
        $writes = $b->job_writes ?? [];
        $changed = 0;
        $batch = (string) Str::ulid();
        DB::transaction(function () use ($pb, $b, $jobOf, &$writes, &$changed, $batch, $by): void {
            $reqs = $pb->requisitions()->whereNull('pb_requisitions.os_order_id')->lockForUpdate()->get();
            foreach ($reqs as $r) {
                $key = PreBudgetSource::rowKey(Formula::text($r->values['style'] ?? ''), null);
                $list = $jobOf[$key] ?? null;
                if ($list === null) {
                    continue;
                }
                $job = implode(', ', $list);
                $now = trim(Formula::text($r->values['job_no'] ?? ''));
                $mine = isset($writes[$r->id]) && $now === $writes[$r->id];
                if (($now !== '' && ! $mine) || $now === $job) {
                    continue;
                }
                $values = $r->values ?? [];
                $values['job_no'] = $list;
                $r->forceFill(['values' => $values, 'version' => $r->version + 1])->saveQuietly();
                PbChange::query()->insert([
                    'id' => (string) Str::ulid(), 'company_id' => $r->company_id, 'subject' => 'REQUISITION', 'subject_id' => $r->id, 'buyer_id' => $r->buyer_id,
                    'kind' => 'EDIT', 'column_key' => 'job_no', 'old_value' => $now === '' ? null : $now, 'new_value' => "{$job} (".__('postbudget.v.job_written', ['no' => $b->label()]).')',
                    'batch' => $batch, 'changed_by' => $by, 'changed_at' => now(),
                ]);
                $writes[$r->id] = $job;
                $changed++;
            }
            $b->forceFill(['job_writes' => $writes ?: null])->saveQuietly();
        });

        return $changed;
    }
}
