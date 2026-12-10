<?php

declare(strict_types=1);

namespace App\Modules\OrderSummary\Support;

/**
 * On an Order Summary model whose change can move a total, the dashboard or
 * who sees what (orders, columns, groups, teams, department heads): any save
 * or delete makes the company's kept figures stale (OsCache).
 */
trait BumpsOsCache
{
    protected static function bootBumpsOsCache(): void
    {
        $bump = fn ($model) => OsCache::bump($model->company_id ?? null);
        static::saved($bump);
        static::deleted($bump);
        if (method_exists(static::class, 'restored')) {
            static::restored($bump);
        }
    }
}
