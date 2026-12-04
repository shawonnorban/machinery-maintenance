<?php

declare(strict_types=1);

namespace App\Modules\OrderSummary\Support;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * A short memory for Order Summary's heavy reads (user, 2026-12-04: on a
 * small server the list's totals and the dashboard took a second or more on
 * every page): kept per company, per person (each sees their own buyers and
 * columns), per Dhaka day (some columns count days) and per question (the
 * filters) — and dropped the moment anything in the company's Order Summary
 * changes: every order, column, group or team write bumps the company's
 * version (BumpsOsCache), so nobody reads a figure older than the last save.
 * Ten minutes at most, whatever happens. A cache that fails only means the
 * figure is worked out again.
 */
final class OsCache
{
    public const TTL = 600;

    public static function version(string $company): int
    {
        try {
            return (int) Cache::get("os:ver:{$company}", 0);
        } catch (Throwable) {
            return 0;
        }
    }

    /** Something changed in the company's Order Summary: what was kept is stale. */
    public static function bump(?string $company): void
    {
        if (! $company) {
            return;
        }
        try {
            Cache::increment("os:ver:{$company}");
        } catch (Throwable) {
            // A cache that cannot be reached keeps nothing either.
        }
    }

    /**
     * @param  array<mixed>  $parts  what makes the answer differ (the person, the filters)
     * @param  callable(): mixed  $work
     */
    public static function remember(string $company, string $what, array $parts, callable $work): mixed
    {
        $key = "os:{$what}:{$company}:".self::version($company).':'.Sheet::today().':'.md5((string) json_encode($parts));
        try {
            return Cache::remember($key, self::TTL, $work);
        } catch (Throwable) {
            return $work();
        }
    }
}
