<?php

declare(strict_types=1);

namespace App\Modules\Transport\Support;

use App\Modules\HrPayroll\Services\WorkingTimeService;
use App\Modules\HrPayroll\Support\HolidayCalendar;
use App\Modules\Tenancy\Models\Factory;
use App\Modules\Transport\Models\TmsDuty;
use App\Modules\Transport\Models\TmsSetting;
use App\Modules\Transport\Models\TmsTrip;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A driver's pay (plan 39/01 §10.6; user, 2026-12-02, corrected the same day):
 *
 *  - OT — from the end of the duty time only (never before it starts):
 *    a fixed amount once a day, by the hour after the duty end, or by the km
 *    run after it (the trip's or day's km, in the share of its time past the
 *    duty end). Company drivers: fixed or by the km; rental drivers: by the
 *    hour (or fixed) — paid to the driver, apart from the vendor's bill;
 *  - holiday pay — on an HR holiday or the factory's weekly off, for the
 *    drivers ticked for it (not all): a fixed amount once a day, by the hour,
 *    or by the km run that day;
 *  - no night bill any more (the column keeps what earlier trips earned), and
 *    nothing else on a trip besides a company driver's salary;
 *  - the way and the rate are the driver's own where set, else the setting's
 *    for his type.
 *
 * An office vehicle's trip is paid when it ends; a rental vehicle's day when
 * the daily duty ends (its trips carry no km or pay). All in Dhaka time,
 * under the setting in force on the day for the driver type — the vehicle's
 * factory's own first, else the company-wide one; with none, nothing is paid
 * and the record says so.
 */
final class TripPay
{
    private const NONE = ['night_bill' => 0, 'holiday_bill' => 0, 'ot_minutes' => 0, 'ot_amount' => 0, 'pay_total' => 0];

    /** The setting in force on a day for a driver type: the factory's own first, else the company-wide one. */
    public static function setting(string $driverType, ?string $factoryId, string $date): ?TmsSetting
    {
        $base = fn () => TmsSetting::query()->where('driver_type', $driverType)->whereDate('effective_from', '<=', $date)->orderByDesc('effective_from');

        return ($factoryId ? $base()->where('factory_id', $factoryId)->first() : null) ?? $base()->whereNull('factory_id')->first();
    }

    /** An HR holiday, or the factory's weekly off (Friday when no factory is known). */
    public static function isHoliday(string $companyId, ?string $factoryId, string $date): bool
    {
        if (HolidayCalendar::isHoliday($companyId, $date)) {
            return true;
        }
        $factory = $factoryId ? Factory::query()->find($factoryId) : null;
        $off = $factory ? app(WorkingTimeService::class)->offDays($factory) : [5];

        return in_array(CarbonImmutable::parse($date, TransportTime::TZ)->dayOfWeekIso, $off, true);
    }

    /**
     * The pay fields of an office vehicle's trip that has started and ended.
     *
     * @return array<string, mixed>
     */
    public static function for(TmsTrip $trip): array
    {
        $start = TransportTime::local($trip->started_at ?? $trip->planned_start_at);
        $end = TransportTime::local($trip->ended_at ?? $trip->planned_end_at ?? $trip->started_at);
        $taken = fn (string $column) => TmsTrip::query()->where('driver_id', $trip->driver_id)->whereKeyNot($trip->id)->where('status', 'COMPLETED')
            ->where($column, '>', 0)->where('started_at', '>=', CarbonImmutable::parse($start->toDateString(), TransportTime::TZ)->utc())
            ->where('started_at', '<', CarbonImmutable::parse($start->toDateString(), TransportTime::TZ)->utc()->addDay())->exists();
        $km = $trip->end_km !== null && $trip->start_km !== null ? max(0, (int) $trip->end_km - (int) $trip->start_km) : null;

        return self::work((string) $trip->company_id, $trip->vehicle_id, $trip->driver_id, $start, $end, $taken('ot_amount'), $taken('holiday_bill'), $km);
    }

    /**
     * The pay fields of a rental vehicle's day that has ended.
     *
     * @return array<string, mixed>
     */
    public static function forDuty(TmsDuty $duty): array
    {
        $km = $duty->end_km !== null ? max(0, (int) $duty->end_km - (int) $duty->start_km) : null;
        $out = self::work((string) $duty->company_id, $duty->vehicle_id, $duty->driver_id, TransportTime::local($duty->started_at), TransportTime::local($duty->ended_at), false, false, $km);
        unset($out['night_bill'], $out['driver_type']);

        return $out;
    }

    /** @return array<string, mixed> */
    private static function work(string $companyId, string $vehicleId, string $driverId, CarbonImmutable $start, CarbonImmutable $end, bool $otTaken, bool $holidayTaken, ?int $km): array
    {
        $factory = DB::table('tms_vehicles')->where('id', $vehicleId)->value('factory_id');
        $driver = DB::table('tms_drivers')->where('id', $driverId)->first(['driver_type', 'holiday_pay', 'holiday_mode', 'holiday_rate', 'ot_mode', 'ot_rate']);
        $type = (string) $driver?->driver_type;
        $day = $start->toDateString();
        $setting = self::setting($type, $factory, $day);
        $holiday = self::isHoliday($companyId, $factory, $day);
        $duty = max(0, (int) $start->diffInMinutes($end, false));

        return ['driver_type' => $type, 'setting_id' => $setting?->id, 'holiday' => $holiday, 'duty_minutes' => $duty]
            + ($setting ? self::amounts($setting, $type, (bool) $driver?->holiday_pay, $holiday, $start, $end, $otTaken, $holidayTaken, $km, $driver) : self::NONE);
    }

    /**
     * The way and rate in force: the driver's own when he has one, else the setting's.
     *
     * @return array{0: string, 1: float}
     */
    public static function rule(TmsSetting $s, ?object $driver, string $kind): array
    {
        $own = $driver?->{$kind.'_mode'} ?? null;
        if ($own) {
            return [$own, (float) ($driver->{$kind.'_rate'} ?? 0)];
        }
        $mode = (string) ($kind === 'ot' ? $s->ot_mode : $s->holiday_mode) ?: 'FIXED';
        $fixed = $kind === 'ot' ? $s->ot_amount : $s->holiday_duty_amount;
        $rate = $kind === 'ot' ? $s->ot_rate : $s->holiday_rate;

        return [$mode, (float) ($mode === 'FIXED' ? $fixed : $rate)];
    }

    /** @return array{night_bill: float, holiday_bill: float, ot_minutes: int, ot_amount: float, pay_total: float} */
    public static function amounts(TmsSetting $s, string $type, bool $holidayPay, bool $holiday, CarbonImmutable $start, CarbonImmutable $end, bool $otTaken = false, bool $holidayTaken = false, ?int $km = null, ?object $driver = null): array
    {
        $at = fn (string $time): CarbonImmutable => CarbonImmutable::parse($start->toDateString().' '.substr($time, 0, 5), TransportTime::TZ);
        $dutyStart = $at((string) $s->duty_start);
        $dutyEnd = $at((string) $s->duty_end);
        // A night duty (20:00–05:00) ends the next morning.
        if ($dutyEnd->lessThanOrEqualTo($dutyStart)) {
            $dutyEnd = $dutyEnd->addDay();
        }
        $duty = max(0, (int) $start->diffInMinutes($end, false));

        // OT — only the time after the duty end.
        $ot = $end->greaterThan($dutyEnd) ? (int) max($start, $dutyEnd)->diffInMinutes($end) : 0;
        [$otMode, $otRate] = self::rule($s, $driver, 'ot');
        $otAmount = match (true) {
            $ot === 0 || $otMode === 'NONE' => 0.0,
            $otMode === 'FIXED' => $otTaken ? 0.0 : $otRate,
            $otMode === 'KM' => $km && $duty > 0 ? round($km * $ot / $duty * $otRate, 2) : 0.0,
            default => round($ot / 60 * $otRate, 2),
        };

        // Holiday pay — the drivers ticked for it.
        $holidayBill = 0.0;
        if ($holiday && $holidayPay) {
            [$hMode, $hRate] = self::rule($s, $driver, 'holiday');
            $holidayBill = match ($hMode) {
                'NONE' => 0.0,
                'HOURLY' => round($duty / 60 * $hRate, 2),
                'KM' => round((int) $km * $hRate, 2),
                default => $holidayTaken ? 0.0 : $hRate,
            };
        }

        return ['night_bill' => 0.0, 'holiday_bill' => $holidayBill, 'ot_minutes' => $ot, 'ot_amount' => $otAmount,
            'pay_total' => round($holidayBill + $otAmount, 2)];
    }
}
