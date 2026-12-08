<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Support;

/**
 * Yarn and Woven Fabric are issued by contract (user, 2026-12-07), yet the
 * budget keeps them job by job. An issue against the contract's pool is
 * spread over its job lines: first over what each line still has (by its
 * balance), so no line goes over while the pool has a balance; anything past
 * the whole balance by each line's budget (evenly when every budget is 0).
 * Rounded to 4 places; the rounding left over goes to the biggest share.
 */
final class ContractPool
{
    /**
     * @param  array<string, float>  $budgets  line id => budget USD
     * @param  array<string, float>  $issued  line id => issued so far
     * @return array<string, float> line id => USD of this issue (lines that get nothing left out)
     */
    public static function spread(array $budgets, array $issued, float $usd): array
    {
        if ($budgets === [] || $usd <= 0) {
            return [];
        }
        $out = array_fill_keys(array_keys($budgets), 0.0);
        $balances = [];
        foreach ($budgets as $id => $b) {
            $balances[$id] = max(0.0, $b - ($issued[$id] ?? 0.0));
        }
        $fromBalance = min($usd, array_sum($balances));
        if ($fromBalance > 0) {
            self::share($out, $balances, $fromBalance);
        }
        $past = $usd - $fromBalance;
        if ($past > 0) {
            $weights = array_map(fn ($b) => max(0.0, $b), $budgets);
            self::share($out, array_sum($weights) > 0 ? $weights : array_fill_keys(array_keys($budgets), 1.0), $past);
        }
        $out = array_map(fn ($v) => round($v, 4), $out);
        $left = round($usd - array_sum($out), 4);
        if (abs($left) > 0) {
            $big = array_search(max($out), $out, true);
            $out[$big] = round($out[$big] + $left, 4);
        }

        return array_filter($out, fn ($v) => $v > 0);
    }

    /** @param  array<string, float>  $out @param  array<string, float>  $weights */
    private static function share(array &$out, array $weights, float $amount): void
    {
        $sum = array_sum($weights);
        foreach ($weights as $id => $w) {
            $out[$id] += $amount * $w / $sum;
        }
    }
}
