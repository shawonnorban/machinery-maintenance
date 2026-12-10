<?php

declare(strict_types=1);

namespace App\Modules\Transport\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What stands in the way of giving a vehicle (and its driver) to requests
 * (plan 39/01 §10.1; user, 2026-12-02). A trip has a start and no "back by"
 * — a vehicle serves several requests in a day — so time clashes are not
 * checked; the Vehicle Schedule shows the day.
 *
 * Errors stop it: the vehicle is in maintenance, inactive or disposed; the
 * driver is inactive; fewer seats than passengers.
 * Warnings are shown and the admin may go ahead (they stay on the trip): a
 * vehicle paper or the driver's licence has expired; the driver's licence
 * class is below what the vehicle asks. A driver with no licence recorded is
 * no warning (user: a vehicle may be given without one).
 */
final class TripCheck
{
    private const RANK = ['LIGHT' => 1, 'MEDIUM' => 2, 'HEAVY' => 3];

    /**
     * @return array{errors: array<string, string>, warnings: list<string>}
     */
    public static function run(string $companyId, string $vehicleId, string $driverId, CarbonImmutable $start, int $passengers): array
    {
        $errors = [];
        $warnings = [];
        $vehicle = DB::table('tms_vehicles')->where('company_id', $companyId)->where('id', $vehicleId)->first();
        $driver = DB::table('tms_drivers')->where('company_id', $companyId)->where('id', $driverId)->first();
        if (! $vehicle) {
            return ['errors' => ['vehicle_id' => __('transport.trip.v.no_vehicle')], 'warnings' => []];
        }
        if (! $driver) {
            return ['errors' => ['driver_id' => __('transport.trip.v.no_driver')], 'warnings' => []];
        }
        if ($vehicle->status !== 'AVAILABLE') {
            $errors['vehicle_id'] = __('transport.trip.v.vehicle_status', ['status' => __('transport.opt.vehicle_status.'.$vehicle->status)]);
        }
        if (! $driver->active) {
            $errors['driver_id'] = __('transport.trip.v.driver_inactive');
        }
        if ($vehicle->seats && $passengers > (int) $vehicle->seats) {
            $errors['vehicle_id'] ??= __('transport.trip.v.seats', ['seats' => $vehicle->seats, 'n' => $passengers]);
        }

        $need = self::RANK[$vehicle->licence_class] ?? 1;
        if ($driver->licence_class !== null && (self::RANK[$driver->licence_class] ?? 0) < $need) {
            $warnings[] = __('transport.trip.v.licence_class', ['driver' => $driver->name, 'has' => __('transport.opt.licence.'.$driver->licence_class), 'need' => __('transport.opt.licence.'.$vehicle->licence_class)]);
        }
        $day = TransportTime::local($start)->toDateString();
        $expired = DB::table('tms_vehicle_papers')->where('vehicle_id', $vehicleId)->where('is_current', true)
            ->whereNotNull('expiry_date')->whereDate('expiry_date', '<', $day)->pluck('paper_type')->all();
        if ($expired !== []) {
            $warnings[] = __('transport.trip.w.papers_expired', ['vehicle' => $vehicle->reg_no, 'papers' => implode(', ', array_map(fn ($p) => __('transport.opt.paper.'.$p), $expired))]);
        }
        if ($driver->licence_expiry && (string) $driver->licence_expiry < $day) {
            $warnings[] = __('transport.trip.w.licence_expired', ['driver' => $driver->name, 'date' => CarbonImmutable::parse($driver->licence_expiry)->format('d/m/Y')]);
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }
}
