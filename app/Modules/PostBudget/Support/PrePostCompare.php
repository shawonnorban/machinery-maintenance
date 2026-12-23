<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Support;

use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PostBudget\Models\PsbIssueLine;
use Illuminate\Support\Collection;

/**
 * Pre vs Post vs Issued (AnnotechERP 41 step 5, user 2026-12-07): for each
 * post-budget, every head's USD three ways — the pre-budget's (as kept when
 * the post-budget was made, PreBudgetSource::snapshot), the post-budget's,
 * and what is issued against it — by job, and Accessories by item. A
 * post-budget typed by hand has no pre figures (has_pre false). Totals are
 * every head, CM in it (as the post-budget's Total Cost).
 */
final class PrePostCompare
{
    public const TOTAL = 'TOTAL';

    /** The figures' heads in the report's order, then the total. */
    public const HEADS = [...Heads::ALL, self::TOTAL];

    public const VIEWS = ['budget', 'contract', 'buyer', 'job'];

    /**
     * Each budget worked out: its heads, jobs and items, pre / post / issued.
     *
     * @param  Collection<int, PsbBudget>  $budgets  with jobs.lines
     * @return list<array<string, mixed>>
     */
    public static function budgets(Collection $budgets): array
    {
        $lineIds = $budgets->flatMap(fn ($b) => $b->jobs->flatMap->lines->pluck('id'))->all();
        $issued = $lineIds === [] ? collect() : PsbIssueLine::query()->join('psb_issues as i', 'i.id', '=', 'psb_issue_lines.issue_id')->whereNull('i.cancelled_at')
            ->whereIn('psb_issue_lines.budget_line_id', $lineIds)->groupBy('psb_issue_lines.budget_line_id')
            ->selectRaw('psb_issue_lines.budget_line_id as line, sum(psb_issue_lines.usd) as usd')->pluck('usd', 'line')->map(fn ($v) => (float) $v);

        return $budgets->map(fn (PsbBudget $b) => self::one($b, $issued))->values()->all();
    }

    /** @param  Collection<string, float>  $issued  line id => issued */
    private static function one(PsbBudget $b, Collection $issued): array
    {
        $snap = $b->pre_snapshot ?: null;
        $rows = $snap['jobs'] ?? [];
        $jobs = [];
        $blank = fn () => array_fill_keys(self::HEADS, ['pre' => 0.0, 'post' => 0.0, 'issued' => 0.0]);
        $items = [];
        foreach ($snap['items'] ?? [] as $k => $i) {
            $items[$k] = ['item' => $i['name'], 'pre' => (float) $i['usd'], 'post' => 0.0, 'issued' => 0.0];
        }
        // Each post job against the pre rows it came from (step 5b: a style each, several in one job), linked
        // when saved; a job of a budget made before that, by Job No or style.
        // A style split over several jobs (user, 2026-12-23): each job its share of the pre row, by its Qty of the style.
        $keysOf = [];
        $claimed = [];
        foreach ($b->jobs as $j) {
            $styles = $j->styles ?: array_values(array_filter([$j->style]));
            $keys = $j->pre_keys ?: ($rows ? PreBudgetSource::match($snap, $j->job_no, $styles) : []);
            // A budget made before 2026-12-23 without links: a pre row goes to the first job that matches it.
            $keysOf[$j->id] = array_values(array_filter($keys, fn ($k) => isset($rows[$k]) && ($j->pre_keys || ! isset($claimed[$k]))));
            foreach ($keysOf[$j->id] as $k) {
                $claimed[$k] = true;
            }
        }
        $shares = StyleRows::shares(array_map(fn ($j) => ['keys' => $keysOf[$j->id], 'qty' => (float) $j->qty, 'rows' => $j->style_rows], $b->jobs->keyBy('id')->all()));
        foreach ($b->jobs as $j) {
            $styles = $j->styles ?: array_values(array_filter([$j->style]));
            $keys = $keysOf[$j->id];
            $e = ['job_no' => $j->job_no, 'style' => implode(', ', $styles) ?: null, 'value_pre' => 0.0, 'value_post' => (float) $j->fob_value, 'in_pre' => $keys !== [], 'in_post' => true, 'h' => $blank()];
            foreach ($keys as $k) {
                $part = $shares[$j->id][$k] ?? 1.0;
                $e['value_pre'] += $part * (float) ($rows[$k]['fob_value'] ?? 0);
                foreach (Heads::ALL as $h) {
                    $e['h'][$h]['pre'] += $part * (float) ($rows[$k]['heads'][$h] ?? 0);
                }
            }
            foreach ($j->lines as $l) {
                $done = (float) ($issued[$l->id] ?? 0);
                $e['h'][$l->head]['post'] += (float) $l->usd;
                $e['h'][$l->head]['issued'] += $done;
                if ($l->head === Heads::ACC) {
                    $k = AccSheet::squash($l->item_name);
                    $items[$k] ??= ['item' => $l->item_name, 'pre' => 0.0, 'post' => 0.0, 'issued' => 0.0];
                    $items[$k]['post'] += (float) $l->usd;
                    $items[$k]['issued'] += $done;
                }
            }
            $jobs[] = $e;
        }
        // Pre rows no post job took: the pre-budget's only.
        foreach ($rows as $k => $r) {
            if (isset($claimed[$k])) {
                continue;
            }
            $e = ['job_no' => $r['job_no'] ?? null, 'style' => $r['style'] ?? null, 'value_pre' => (float) ($r['fob_value'] ?? 0), 'value_post' => 0.0, 'in_pre' => true, 'in_post' => false, 'h' => $blank()];
            foreach (Heads::ALL as $h) {
                $e['h'][$h]['pre'] = (float) ($r['heads'][$h] ?? 0);
            }
            $jobs[] = $e;
        }
        foreach ($jobs as &$j) {
            foreach (['pre', 'post', 'issued'] as $w) {
                $j['h'][self::TOTAL][$w] = array_sum(array_map(fn ($h) => $j['h'][$h][$w], Heads::ALL));
            }
            $j['h'] = self::rounded($j['h']);
        }
        unset($j);
        $heads = $blank();
        foreach ($jobs as $j) {
            foreach (self::HEADS as $h) {
                foreach (['pre', 'post', 'issued'] as $w) {
                    $heads[$h][$w] += $j['h'][$h][$w];
                }
            }
        }
        uasort($items, fn ($a, $b) => strcasecmp((string) $a['item'], (string) $b['item']));

        return [
            'budget_no' => $b->label(), 'pre_budget_no' => $b->pre_budget_no, 'has_pre' => $snap !== null, 'contract_no' => $b->contract_no, 'buyer' => $b->buyer_name,
            'status' => $b->status, 'budget_date' => $b->budget_date?->toDateString(), 'taken_at' => $snap['taken_at'] ?? null,
            'value_pre' => round(array_sum(array_column($jobs, 'value_pre')), 2), 'value_post' => round(array_sum(array_column($jobs, 'value_post')), 2),
            'h' => self::rounded($heads), 'jobs' => array_values($jobs),
            'items' => array_values(array_map(fn ($i) => ['item' => $i['item'], 'pre' => round($i['pre'], 2), 'post' => round($i['post'], 2), 'issued' => round($i['issued'], 2)], $items)),
        ];
    }

    /**
     * The report's rows by view: a budget each, or added up by contract or
     * buyer, or a job each (of every budget).
     *
     * @param  list<array<string, mixed>>  $budgets  from budgets()
     * @return list<array<string, mixed>>
     */
    public static function rows(array $budgets, string $view): array
    {
        if ($view === 'job') {
            $out = [];
            foreach ($budgets as $b) {
                foreach ($b['jobs'] as $j) {
                    $out[] = ['key' => $b['budget_no'].'|'.($j['job_no'] ?? $j['style']), 'budget_no' => $b['budget_no'], 'pre_budget_no' => $b['pre_budget_no'], 'has_pre' => $b['has_pre'],
                        'contract_no' => $b['contract_no'], 'buyer' => $b['buyer'], 'job_no' => $j['job_no'], 'style' => $j['style'], 'in_pre' => $j['in_pre'], 'in_post' => $j['in_post'],
                        'value_pre' => round($j['value_pre'], 2), 'value_post' => round($j['value_post'], 2), 'h' => $j['h']];
                }
            }

            return $out;
        }
        if ($view === 'budget') {
            return array_map(fn ($b) => ['key' => $b['budget_no']] + array_diff_key($b, ['jobs' => true, 'items' => true]), $budgets);
        }
        $field = $view === 'contract' ? 'contract_no' : 'buyer';
        $groups = [];
        foreach ($budgets as $b) {
            $groups[mb_strtoupper((string) $b[$field])][] = $b;
        }
        $out = [];
        foreach ($groups as $g) {
            $h = array_fill_keys(self::HEADS, ['pre' => 0.0, 'post' => 0.0, 'issued' => 0.0]);
            foreach ($g as $b) {
                foreach (self::HEADS as $k) {
                    foreach (['pre', 'post', 'issued'] as $w) {
                        $h[$k][$w] += $b['h'][$k][$w];
                    }
                }
            }
            $out[] = [
                'key' => (string) $g[0][$field], 'contract_no' => $view === 'contract' ? $g[0]['contract_no'] : null, 'buyer' => $view === 'buyer' ? $g[0]['buyer'] : implode(', ', array_unique(array_column($g, 'buyer'))),
                'budgets' => count($g), 'budget_nos' => array_column($g, 'budget_no'), 'has_pre' => in_array(true, array_column($g, 'has_pre'), true),
                'value_pre' => round(array_sum(array_column($g, 'value_pre')), 2), 'value_post' => round(array_sum(array_column($g, 'value_post')), 2), 'h' => self::rounded($h),
            ];
        }
        usort($out, fn ($a, $b) => strcasecmp($a['key'], $b['key']));

        return $out;
    }

    /**
     * The rows' sum, each head three ways (`h`), and the same over the rows
     * with a pre-budget only (`base`): Post − Pre is worked out from that, so
     * a budget typed by hand (Post, no Pre) does not show as a difference.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public static function total(array $rows): array
    {
        $sum = function (array $rows): array {
            $h = array_fill_keys(self::HEADS, ['pre' => 0.0, 'post' => 0.0, 'issued' => 0.0]);
            foreach ($rows as $r) {
                foreach (self::HEADS as $k) {
                    foreach (['pre', 'post', 'issued'] as $w) {
                        $h[$k][$w] += $r['h'][$k][$w];
                    }
                }
            }

            return self::rounded($h);
        };

        return ['value_pre' => round(array_sum(array_column($rows, 'value_pre')), 2), 'value_post' => round(array_sum(array_column($rows, 'value_post')), 2),
            'h' => $sum($rows), 'base' => $sum(array_values(array_filter($rows, fn ($r) => ! empty($r['has_pre'])))), 'has_pre' => in_array(true, array_map(fn ($r) => ! empty($r['has_pre']), $rows), true)];
    }

    /** Post − Pre as a % of Pre (null when there is no Pre). */
    public static function diffPct(float $pre, float $post): ?float
    {
        return abs($pre) < 0.005 ? null : round(($post - $pre) / $pre * 100, 2);
    }

    /** @param  array<string, array{pre: float, post: float, issued: float}>  $h */
    private static function rounded(array $h): array
    {
        return array_map(fn ($x) => ['pre' => round($x['pre'], 2), 'post' => round($x['post'], 2), 'issued' => round($x['issued'], 2)], $h);
    }
}
