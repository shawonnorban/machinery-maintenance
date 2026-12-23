<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Support;

use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PostBudget\Models\PsbIssueLine;
use App\Modules\PreBudget\Models\PbBudget;

/**
 * The post-budget's revise after its pre-budget's (AnnotechERP 41 step 6,
 * user 2026-12-07: reviewed, then saved; only the pre-budget's change is
 * added to what the post-budget has — hand changes stay). For each job, each
 * manual head, Qty and Value: the post-budget now | the pre-budget before
 * (kept when made) | the pre-budget's new revision (its rows the job came
 * from) | the change (new − before) | the post-budget after (now + change).
 * Styles new in the revision come as rows of their own (their Job No if the
 * revision gives one, else typed); a job whose styles the revision dropped is
 * marked to go (not if issued against). Accessories come from the cost sheet
 * import, so they are only shown: the pre-budget's BOM before and after.
 */
final class PostRevise
{
    /** @return array<string, mixed> */
    public static function preview(PsbBudget $b, PbBudget $new): array
    {
        $old = $b->pre_snapshot ?? ['jobs' => [], 'items' => []];
        $snap = PreBudgetSource::snapshot($new);
        $b->loadMissing('jobs.lines');
        $lineIds = $b->jobs->flatMap->lines->pluck('id')->all();
        $issued = $lineIds === [] ? collect() : PsbIssueLine::query()->join('psb_issues as i', 'i.id', '=', 'psb_issue_lines.issue_id')->whereNull('i.cancelled_at')
            ->whereIn('psb_issue_lines.budget_line_id', $lineIds)->groupBy('psb_issue_lines.budget_line_id')
            ->selectRaw('psb_issue_lines.budget_line_id as line, sum(psb_issue_lines.usd) as usd')->pluck('usd', 'line')->map(fn ($v) => (float) $v);
        // `$part`: this job's share of each pre row — a style split over several jobs (2026-12-23) gives each its part of the change.
        $sum = function (array $rows, array $keys, array $part): array {
            $out = ['qty' => 0.0, 'fob_value' => 0.0, 'heads' => array_fill_keys(Heads::ALL, 0.0)];
            foreach ($keys as $k) {
                if (! isset($rows[$k])) {
                    continue;
                }
                $f = $part[$k] ?? 1.0;
                $out['qty'] += $f * (float) ($rows[$k]['qty'] ?? 0);
                $out['fob_value'] += $f * (float) ($rows[$k]['fob_value'] ?? 0);
                foreach (Heads::ALL as $h) {
                    $out['heads'][$h] += $f * (float) ($rows[$k]['heads'][$h] ?? 0);
                }
            }

            return $out;
        };
        $claimed = [];
        $jobs = [];
        $keysOf = [];
        foreach ($b->jobs as $j) {
            $keysOf[$j->id] = $j->pre_keys ?: PreBudgetSource::match($old, $j->job_no, $j->styles ?: array_values(array_filter([$j->style])));
        }
        $shares = StyleRows::shares(array_map(fn ($j) => ['keys' => $keysOf[$j->id], 'qty' => (float) $j->qty, 'rows' => $j->style_rows], $b->jobs->keyBy('id')->all()));
        foreach ($b->jobs as $j) {
            $styles = $j->styles ?: array_values(array_filter([$j->style]));
            $keys = $keysOf[$j->id];
            foreach ($keys as $k) {
                $claimed[$k] = true;
            }
            $before = $sum($old['jobs'] ?? [], $keys, $shares[$j->id] ?? []);
            $after = $sum($snap['jobs'], $keys, $shares[$j->id] ?? []);
            $now = array_fill_keys(Heads::MANUAL, null);
            $done = 0.0;
            foreach ($j->lines as $l) {
                $done += (float) ($issued[$l->id] ?? 0);
                if ($l->head !== Heads::ACC) {
                    $now[$l->head] = (float) $now[$l->head] + (float) $l->usd;
                }
            }
            $heads = [];
            foreach (Heads::MANUAL as $h) {
                $change = round($after['heads'][$h] - $before['heads'][$h], 2);
                $heads[$h] = ['now' => $now[$h] === null ? null : round($now[$h], 2), 'pre_old' => round($before['heads'][$h], 2), 'pre_new' => round($after['heads'][$h], 2),
                    'change' => $change, 'next' => $now[$h] === null && abs($change) < 0.005 ? null : round((float) $now[$h] + $change, 2)];
            }
            $gone = $keys !== [] && array_diff($keys, array_keys($snap['jobs'])) === $keys;
            $jobs[] = [
                'id' => $j->id, 'job_no' => $j->job_no, 'styles' => $styles, 'pre_keys' => array_values(array_intersect($keys, array_keys($snap['jobs']))) ?: $keys,
                'job_locked' => collect($keys)->contains(fn ($k) => ! empty($snap['jobs'][$k]['job_no'])), 'new' => false, 'gone' => $gone, 'issued' => round($done, 2),
                'qty' => ['now' => round((float) $j->qty, 3), 'change' => round($after['qty'] - $before['qty'], 3), 'next' => round((float) $j->qty + $after['qty'] - $before['qty'], 3)],
                'fob_value' => ['now' => round((float) $j->fob_value, 2), 'change' => round($after['fob_value'] - $before['fob_value'], 2), 'next' => round((float) $j->fob_value + $after['fob_value'] - $before['fob_value'], 2)],
                'heads' => $heads, 'acc' => ['pre_old' => round($before['heads'][Heads::ACC], 2), 'pre_new' => round($after['heads'][Heads::ACC], 2)],
            ];
        }
        // Styles the revision adds: a row each, with the revision's figures.
        foreach ($snap['jobs'] as $k => $r) {
            if (isset($claimed[$k])) {
                continue;
            }
            $heads = [];
            foreach (Heads::MANUAL as $h) {
                $v = round((float) ($r['heads'][$h] ?? 0), 2);
                $heads[$h] = ['now' => null, 'pre_old' => 0.0, 'pre_new' => $v, 'change' => $v, 'next' => abs($v) < 0.005 ? null : $v];
            }
            $jobs[] = [
                'id' => null, 'job_no' => $r['job_no'] ?? null, 'styles' => array_values(array_filter([$r['style'] ?? null])), 'pre_keys' => [$k],
                'job_locked' => ! empty($r['job_no']), 'new' => true, 'gone' => false, 'issued' => 0.0,
                'qty' => ['now' => 0.0, 'change' => (float) ($r['qty'] ?? 0), 'next' => (float) ($r['qty'] ?? 0)],
                'fob_value' => ['now' => 0.0, 'change' => (float) ($r['fob_value'] ?? 0), 'next' => (float) ($r['fob_value'] ?? 0)],
                'heads' => $heads, 'acc' => ['pre_old' => 0.0, 'pre_new' => round((float) ($r['heads'][Heads::ACC] ?? 0), 2)],
            ];
        }

        return [
            'budget_no' => $b->label(), 'next_label' => $b->budget_no.($new->revision_no ? "-R{$new->revision_no}" : ''), 'version' => $b->version,
            'pre_old' => $b->pre_budget_no, 'pre_new' => $new->label(), 'contract_no' => $b->contract_no, 'buyer' => $b->buyer_name, 'buyer_id' => $b->buyer_id,
            'budget_date' => $b->budget_date?->toDateString(), 'remarks' => $b->remarks, 'jobs' => $jobs,
        ];
    }

    /**
     * The post-budget as it is, kept before a revise: each job's styles, Qty,
     * Value and every head's USD, and the totals.
     *
     * @return array<string, mixed>
     */
    public static function freeze(PsbBudget $b): array
    {
        $b->loadMissing('jobs.lines');
        $jobs = $b->jobs->map(function ($j) {
            $heads = array_fill_keys(Heads::ALL, 0.0);
            foreach ($j->lines as $l) {
                $heads[$l->head] += (float) $l->usd;
            }

            return ['job_no' => $j->job_no, 'styles' => $j->styles ?: array_values(array_filter([$j->style])), 'qty' => (float) $j->qty, 'fob_value' => (float) $j->fob_value,
                'heads' => array_map(fn ($v) => round($v, 2), $heads)];
        })->values()->all();

        return ['jobs' => $jobs, 'totals' => Heads::totals($jobs), 'pre_snapshot' => $b->pre_snapshot];
    }
}
