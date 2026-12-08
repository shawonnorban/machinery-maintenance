<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Support;

/**
 * A post-budget's heads (user, 2026-12-06): every one is issued against. The
 * merchandiser types each manual head's USD per job; Accessories come one
 * line per item from the Excel import (step 2). The names follow Pre-Budget's
 * Budget Report so the later Pre vs Post comparison lines up.
 */
final class Heads
{
    public const YARN = 'YARN';

    public const WOVEN = 'WOVEN';

    public const AOP = 'AOP';

    public const EMB = 'EMB';

    public const KNIT = 'KNIT';

    public const DYE = 'DYE';

    public const CM = 'CM';

    public const ACC = 'ACC';

    /** Typed by hand, one USD per job each, in the screen's order. */
    public const MANUAL = [self::YARN, self::WOVEN, self::KNIT, self::DYE, self::AOP, self::EMB, self::CM];

    /**
     * Issued by CONTRACT, not job by job (user, 2026-12-07: "Yarn ও Woven
     * Fabric জব নাম্বার ধরে ইস্যু করে না কন্ট্রাক্ট নাম্বার ধরে"): the issue page
     * shows one line for the whole contract, and an issue is spread over the
     * jobs' lines (ContractPool::spread).
     */
    public const BY_CONTRACT = [self::YARN, self::WOVEN];

    /** Every head, in the Statement's order. */
    public const ALL = [self::YARN, self::WOVEN, self::KNIT, self::DYE, self::AOP, self::EMB, self::ACC, self::CM];

    /** Total Cost is every head, CM included (user, 2026-12-07: "CM যোগ হয়ে Total Cost"). */
    public const COST = self::ALL;

    /**
     * MATCHED (user, 2026-12-06): every head's USD (the Total Cost, CM in it) against
     * the Value — 100% when the Value is fully shared out over the heads. A
     * few cents either way is rounding, not a gap. Never blocks a save; the
     * screens mark it red.
     */
    public static function matched(float $value, float $sum): bool
    {
        return abs($value - $sum) < 1.0;
    }

    /**
     * A budget's figures from its jobs and lines: Qty, Value, each head's
     * USD, Total Cost (CM in it), each as a share of the Value, and MATCHED.
     *
     * @param  iterable<array{qty: float, fob_value: float, heads: array<string, float>}>  $jobs
     * @return array<string, float>
     */
    public static function totals(iterable $jobs): array
    {
        $t = ['qty' => 0.0, 'fob_value' => 0.0] + array_fill_keys(self::ALL, 0.0);
        foreach ($jobs as $j) {
            $t['qty'] += (float) $j['qty'];
            $t['fob_value'] += (float) $j['fob_value'];
            foreach (self::ALL as $h) {
                $t[$h] += (float) ($j['heads'][$h] ?? 0);
            }
        }
        $t['total_cost'] = array_sum(array_map(fn ($h) => $t[$h], self::COST));
        $sum = $t['total_cost'];
        $pct = fn (float $v) => $t['fob_value'] > 0 ? $v / $t['fob_value'] * 100 : 0.0;
        foreach ([...self::ALL, 'total_cost'] as $k) {
            $t["{$k}_pct"] = round($pct($t[$k]), 4);
        }
        $t['matched_pct'] = round($pct($sum), 4);
        $t['gap'] = round($t['fob_value'] - $sum, 4); // the Value not shared out (+) or shared out twice (−)
        $t['matched'] = self::matched($t['fob_value'], $sum);

        return $t;
    }
}
