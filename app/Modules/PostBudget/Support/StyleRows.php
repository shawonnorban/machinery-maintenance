<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Support;

/**
 * A job's styles, each with its own Qty, Value and head USD (AnnotechERP 41,
 * user 2026-12-23: "পরিমাণ, মূল্য আলাদা করে দেখাতে হবে — কোন স্টাইলের কত
 * ভেলু"). One job holds several styles (step 5b); the job keeps the totals —
 * issue, the statement, Pre vs Post and the reports go by job — and
 * `psb_budget_jobs.style_rows` keeps how they split by style, for the budget
 * screen. A row: style, styles, pre_keys, qty, fob_value, heads (manual heads,
 * null = blank).
 */
final class StyleRows
{
    /**
     * A job's rows split by its pre-budget rows (a style each), made to add up
     * to the job's own figures.
     *
     * @param  array{qty: float, fob_value: float, heads: array<string, ?float>}  $target
     * @param  list<string>  $keys
     * @param  array<string, array<string, mixed>>  $snap  the pre snapshot's jobs
     * @return list<array<string, mixed>>
     */
    public static function split(array $target, array $keys, array $snap): array
    {
        $rows = [];
        foreach ($keys as $k) {
            if (isset($snap[$k])) {
                $rows[] = self::fromPre($k, $snap[$k]);
            }
        }

        return self::fit($rows, $target);
    }

    /**
     * A job's rows after its pre-budget's revise (step 6): each row gets its
     * own styles' change (new − before), a row whose styles the revision
     * dropped goes, a style the revision adds to the job comes with the
     * revision's figures; then made to add up to the job as reviewed.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, array<string, mixed>>  $old  the pre snapshot's jobs before
     * @param  array<string, array<string, mixed>>  $new  and after
     * @param  array{qty: float, fob_value: float, heads: array<string, ?float>}  $target
     * @param  list<string>  $keys  the job's pre rows now
     * @param  array<string, float>  $share  this job's share of each pre row (a style split over jobs gets its part of the change)
     * @return list<array<string, mixed>>
     */
    public static function revise(array $rows, array $old, array $new, array $target, array $keys, array $share = []): array
    {
        $count = [];
        foreach ($rows as $r) {
            foreach ($r['pre_keys'] ?? [] as $k) {
                $count[$k] = ($count[$k] ?? 0) + 1;
            }
        }
        $delta = function (array $ks, string $field, ?string $head = null) use ($old, $new, $share, $count): float {
            $d = 0.0;
            foreach ($ks as $k) {
                $part = ($share[$k] ?? 1.0) / max(1, $count[$k] ?? 1);
                $d += $part * ($head === null
                    ? (float) ($new[$k][$field] ?? 0) - (float) ($old[$k][$field] ?? 0)
                    : (float) ($new[$k]['heads'][$head] ?? 0) - (float) ($old[$k]['heads'][$head] ?? 0));
            }

            return $d;
        };
        $out = [];
        $claimed = [];
        foreach ($rows as $r) {
            $ks = $r['pre_keys'] ?? [];
            foreach ($ks as $k) {
                $claimed[$k] = true;
            }
            if ($ks !== [] && array_diff($ks, array_keys($new)) === $ks) {
                continue;
            }
            $r['qty'] = round((float) ($r['qty'] ?? 0) + $delta($ks, 'qty'), 3);
            $r['fob_value'] = round((float) ($r['fob_value'] ?? 0) + $delta($ks, 'fob_value'), 4);
            foreach (Heads::MANUAL as $h) {
                $c = $delta($ks, '', $h);
                $v = $r['heads'][$h] ?? null;
                $r['heads'][$h] = $v === null && abs($c) < 0.005 ? null : round((float) $v + $c, 4);
            }
            $out[] = $r;
        }
        foreach ($keys as $k) {
            if (! isset($claimed[$k]) && isset($new[$k])) {
                $out[] = self::fromPre($k, $new[$k]);
            }
        }

        return self::fit($out, $target);
    }

    /**
     * The rows made to add up to the job's own figures (hand changes made at
     * job level): what differs goes on the row with the largest Value; a head
     * the job has blank is blank on every row.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array{qty: float, fob_value: float, heads: array<string, ?float>}  $target
     * @return list<array<string, mixed>>
     */
    public static function fit(array $rows, array $target): array
    {
        if ($rows === []) {
            return [];
        }
        $big = 0;
        foreach ($rows as $i => $r) {
            if ((float) $r['fob_value'] > (float) $rows[$big]['fob_value']) {
                $big = $i;
            }
        }
        foreach (['qty' => 3, 'fob_value' => 4] as $f => $dp) {
            $rows[$big][$f] = round((float) $rows[$big][$f] + (float) $target[$f] - array_sum(array_map(fn ($r) => (float) $r[$f], $rows)), $dp);
        }
        foreach (Heads::MANUAL as $h) {
            $want = $target['heads'][$h] ?? null;
            if ($want === null) {
                foreach ($rows as $i => $r) {
                    $rows[$i]['heads'][$h] = null;
                }

                continue;
            }
            $sum = array_sum(array_map(fn ($r) => (float) ($r['heads'][$h] ?? 0), $rows));
            $rows[$big]['heads'][$h] = round((float) ($rows[$big]['heads'][$h] ?? 0) + (float) $want - $sum, 4);
        }

        return $rows;
    }

    /**
     * Each job's share of the pre-budget rows it holds (user, 2026-12-23: one
     * style may be split over several jobs): a style on one job is all that
     * job's; on several, shared by the Qty each job has of it (its style row,
     * or the job's own Qty when the style is its only one), else evenly.
     *
     * @param  array<string, array{keys: list<string>, qty: float, rows: ?array}>  $jobs  job id => its pre rows, Qty and style rows
     * @return array<string, array<string, float>> job id => pre key => share (0–1)
     */
    public static function shares(array $jobs): array
    {
        $qty = [];
        foreach ($jobs as $id => $j) {
            foreach ($j['keys'] as $k) {
                $q = null;
                if (! empty($j['rows'])) {
                    foreach ($j['rows'] as $r) {
                        $rk = $r['pre_keys'] ?? [];
                        if (in_array($k, $rk, true)) {
                            $q = (float) $q + (float) ($r['qty'] ?? 0) / max(1, count($rk));
                        }
                    }
                } elseif (count($j['keys']) === 1) {
                    $q = (float) $j['qty'];
                }
                $qty[$k][$id] = $q;
            }
        }
        $out = [];
        foreach ($qty as $k => $by) {
            $known = array_filter($by, fn ($v) => $v !== null);
            $total = array_sum($known);
            foreach ($by as $id => $q) {
                $out[$id][$k] = count($by) === 1 ? 1.0 : (count($known) === count($by) && $total > 0 ? $q / $total : 1 / count($by));
            }
        }

        return $out;
    }

    /** @return array<string, mixed> a row from a pre-budget row */
    private static function fromPre(string $key, array $r): array
    {
        $heads = [];
        foreach (Heads::MANUAL as $h) {
            $heads[$h] = round((float) ($r['heads'][$h] ?? 0), 4);
        }
        $style = trim((string) ($r['style'] ?? '')) ?: null;

        return ['style' => $style, 'styles' => $style === null ? [] : [$style], 'pre_keys' => [$key], 'qty' => round((float) ($r['qty'] ?? 0), 3),
            'fob_value' => round((float) ($r['fob_value'] ?? 0), 4), 'heads' => $heads];
    }
}
