<?php

declare(strict_types=1);

namespace App\Modules\Transport\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * A vehicle's odometer across meter changes (AnnotechERP 39, plan §9 #7).
 * Once a change is approved the vehicle reads from the new meter: a reading
 * taken before the change never moves the vehicle's reading again, and a
 * fuel fill is compared with the fills after it — the km between two fills
 * either side of it are the old meter's rest plus the new meter's start.
 */
final class TmsMeter
{
    /** The last approved change at or before `$at` (or the last of all), if any. */
    public static function lastChange(string $vehicleId, ?CarbonInterface $at = null): ?object
    {
        return DB::table('tms_meter_changes')->where('vehicle_id', $vehicleId)->where('status', 'APPROVED')
            ->when($at, fn ($q) => $q->where('changed_at', '<=', $at->utc()))
            ->orderByDesc('changed_at')->first(['id', 'changed_at', 'old_end_km', 'new_start_km']);
    }

    /** The vehicle's reading moves on to `$km` if it is ahead and was read on the meter now fitted. */
    public static function bump(string $vehicleId, int $km, ?CarbonInterface $at = null): void
    {
        $change = self::lastChange($vehicleId);
        if ($change && $at !== null && $at->lessThan(CarbonImmutable::parse($change->changed_at, 'UTC'))) {
            return;
        }
        DB::table('tms_vehicles')->where('id', $vehicleId)
            ->where(fn ($q) => $q->whereNull('odometer_km')->orWhere('odometer_km', '<', $km))
            ->update(['odometer_km' => $km, 'updated_at' => now()]);
    }
}
