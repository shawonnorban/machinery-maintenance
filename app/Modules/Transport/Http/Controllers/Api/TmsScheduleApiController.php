<?php

declare(strict_types=1);

namespace App\Modules\Transport\Http\Controllers\Api;

use App\Modules\Transport\Models\TmsDuty;
use App\Modules\Transport\Models\TmsTrip;
use App\Modules\Transport\Support\TransportTime;
use App\Modules\Transport\Support\TripPay;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use App\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Vehicle Schedule (AnnotechERP 39, step 2; user 2026-12-02: needed): one
 * day, every vehicle not disposed, with the trips that touch that day placed
 * on the clock (start and end as minutes from Dhaka midnight, clipped to the
 * day) and its state — so the admin sees who is free before giving a
 * vehicle. The drivers' side: each driver's trips that day and duty hours
 * against the type's limit.
 */
class TmsScheduleApiController extends ApiController
{
    public function __invoke(Request $request): JsonResponse
    {
        $this->allowEither('transport.manage', 'transport.view');
        $day = $request->validate(['date' => ['nullable', 'date']])['date'] ?? TransportTime::today();
        $from = CarbonImmutable::parse($day, TransportTime::TZ)->utc();
        $to = $from->addDay();

        // A trip has no "back by": it lasts till it ends — or, not ended, an hour on the clock.
        $trips = TmsTrip::query()->where('status', '!=', 'CANCELLED')->where('planned_start_at', '<', $to)
            ->whereRaw("coalesce(ended_at, planned_end_at, coalesce(started_at, planned_start_at) + interval '1 hour') > ?", [$from])
            ->orderBy('planned_start_at')->get();
        $duties = TmsDuty::query()->where('started_at', '<', $to)->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $from))->get()->keyBy('vehicle_id');
        $drivers = DB::table('tms_drivers')->whereIn('id', $trips->pluck('driver_id')->unique())->get(['id', 'name', 'phone', 'driver_type', 'driver_code'])->keyBy('id');
        $minute = fn (CarbonImmutable $t): int => (int) max(0, min(1440, $from->diffInMinutes($t, false)));
        $block = function (TmsTrip $t) use ($drivers, $minute): array {
            $start = $t->started_at ?? $t->planned_start_at;
            $end = $t->ended_at ?? $t->planned_end_at ?? $start->addHour();
            $d = $drivers[$t->driver_id] ?? null;

            return [
                'trip_no' => $t->trip_no, 'status' => $t->status, 'destination' => $t->destination, 'passengers' => $t->passengers,
                'driver' => $d?->name, 'driver_phone' => $d?->phone, 'start' => TransportTime::field($start), 'end' => TransportTime::field($end),
                'from_min' => $minute(CarbonImmutable::instance($start)), 'to_min' => $minute(CarbonImmutable::instance($end)),
            ];
        };

        $company = app(TenantContext::class)->companyId();
        $owners = DB::table('tms_drivers')->where('company_id', $company)->get(['id', 'name', 'phone'])->keyBy('id');
        $jobs = DB::table('tms_maintenance_bills')->where('company_id', $company)->where('status', 'OPEN')->orderBy('opened_at')->get(['vehicle_id', 'job_no', 'problem', 'opened_at'])->keyBy('vehicle_id');
        $vehicles = DB::table('tms_vehicles')->where('company_id', $company)->where('status', '!=', 'DISPOSED')->orderBy('reg_no')
            ->get(['id', 'reg_no', 'name', 'category', 'seats', 'status', 'ownership', 'factory_id', 'driver_id', 'odometer_km'])
            ->map(function ($v) use ($trips, $block, $duties, $minute, $owners, $jobs): array {
                $mine = $trips->where('vehicle_id', $v->id)->values();
                $duty = $duties[$v->id] ?? null;
                $job = $jobs[$v->id] ?? null;
                // Where the vehicle stands on the day: on a trip now, given for later, free, or out of service.
                $state = match (true) {
                    $v->status === 'MAINTENANCE' => 'MAINTENANCE',
                    $v->status === 'INACTIVE' => 'INACTIVE',
                    $mine->contains('status', 'STARTED') => 'ON_TRIP',
                    $mine->contains('status', 'SCHEDULED') => 'ASSIGNED',
                    default => 'FREE',
                };

                return ['id' => $v->id, 'reg_no' => $v->reg_no, 'name' => $v->name, 'category' => $v->category, 'seats' => $v->seats,
                    'status' => $v->status, 'ownership' => $v->ownership, 'state' => $state, 'odometer_km' => $v->odometer_km,
                    'driver' => $owners[$v->driver_id]->name ?? null, 'driver_phone' => $owners[$v->driver_id]->phone ?? null,
                    'done' => $mine->where('status', 'COMPLETED')->count(),
                    'job' => $job ? ['job_no' => $job->job_no, 'problem' => $job->problem, 'days' => (int) CarbonImmutable::parse($job->opened_at)->diffInDays(now())] : null,
                    'busy' => $mine->isNotEmpty() || $duty !== null, 'trips' => $mine->map($block)->all(),
                    // A rental vehicle's day on duty, under its trips.
                    'duty' => $duty ? ['from_min' => $minute(CarbonImmutable::instance($duty->started_at)), 'to_min' => $minute(CarbonImmutable::instance($duty->ended_at ?? now())),
                        'start' => TransportTime::field($duty->started_at), 'end' => TransportTime::field($duty->ended_at), 'open' => $duty->ended_at === null] : null];
            })->all();

        $driverRows = $trips->groupBy('driver_id')->map(function ($list, $driverId) use ($drivers, $day, $block): array {
            $d = $drivers[$driverId] ?? null;
            $minutes = (int) $list->sum(fn (TmsTrip $t) => ($t->started_at ?? $t->planned_start_at)->diffInMinutes($t->ended_at ?? $t->planned_end_at ?? ($t->started_at ?? $t->planned_start_at)->addHour()));
            $factory = DB::table('tms_vehicles')->where('id', $list->first()->vehicle_id)->value('factory_id');
            $limit = (float) (TripPay::setting((string) $d?->driver_type, $factory, $day)?->duty_limit_hours ?? 12);

            return ['driver' => $d?->name, 'driver_code' => $d?->driver_code, 'driver_type' => $d?->driver_type, 'trips' => $list->count(),
                'duty_hours' => round($minutes / 60, 1), 'limit' => $limit, 'over' => $minutes > $limit * 60, 'blocks' => $list->map($block)->values()->all()];
        })->sortBy('driver')->values()->all();

        return ApiResponse::ok([
            'date' => $day, 'vehicles' => $vehicles, 'drivers' => $driverRows,
            'summary' => ['vehicles' => count($vehicles), 'busy' => collect($vehicles)->where('busy', true)->count(),
                'on_trip' => collect($vehicles)->where('state', 'ON_TRIP')->count(), 'assigned' => collect($vehicles)->where('state', 'ASSIGNED')->count(),
                'free' => collect($vehicles)->where('state', 'FREE')->count(), 'maintenance' => collect($vehicles)->where('state', 'MAINTENANCE')->count(),
                'trips' => $trips->count()],
        ]);
    }
}
