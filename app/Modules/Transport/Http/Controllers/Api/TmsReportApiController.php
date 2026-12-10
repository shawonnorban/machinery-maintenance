<?php

declare(strict_types=1);

namespace App\Modules\Transport\Http\Controllers\Api;

use App\Modules\Transport\Models\TmsServicePlan;
use App\Modules\Transport\Resources\TmsServicePlanResource;
use App\Modules\Transport\Support\TransportCosts;
use App\Modules\Transport\Support\TransportLists as L;
use App\Modules\Transport\Support\TransportTime;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use App\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Transport → Reports (AnnotechERP 39, step 5): the dashboard, what the
 * vehicles cost (by vehicle or by month, with cost per km), fuel efficiency,
 * each driver's work and pay, and use by department (TransportCosts). Each
 * takes a span of Dhaka days — this month so far unless given.
 */
class TmsReportApiController extends ApiController
{
    public function costs(Request $request): JsonResponse
    {
        [$from, $to] = $this->span($request);
        $by = $request->validate(['by' => ['nullable', Rule::in(['vehicle', 'month'])]])['by'] ?? 'vehicle';
        $rows = $by === 'month' ? TransportCosts::byMonth($from, $to) : TransportCosts::byVehicle($from, $to);
        $totals = ['km' => array_sum(array_column($rows, 'km'))];
        foreach ([...TransportCosts::KINDS, 'total'] as $k) {
            $totals[$k] = round(array_sum(array_column($rows, $k)), 2);
        }
        $totals['per_km'] = $totals['km'] > 0 ? round($totals['total'] / $totals['km'], 2) : null;

        return ApiResponse::ok(['from' => $from, 'to' => $to, 'by' => $by, 'rows' => $rows, 'totals' => $totals]);
    }

    public function fuel(Request $request): JsonResponse
    {
        [$from, $to] = $this->span($request);

        return ApiResponse::ok(['from' => $from, 'to' => $to, 'rows' => TransportCosts::fuel($from, $to)]);
    }

    public function drivers(Request $request): JsonResponse
    {
        [$from, $to] = $this->span($request);

        return ApiResponse::ok(['from' => $from, 'to' => $to, 'rows' => TransportCosts::drivers($from, $to)]);
    }

    public function departments(Request $request): JsonResponse
    {
        [$from, $to] = $this->span($request);

        return ApiResponse::ok(['from' => $from, 'to' => $to, 'rows' => TransportCosts::departments($from, $to)]);
    }

    /** The fleet today, what waits on someone, what falls due, and the month's cost so far. */
    public function dashboard(): JsonResponse
    {
        $this->allowEither('transport.manage', 'transport.view', 'transport.approve');
        $company = app(TenantContext::class)->companyId();
        $q = fn (string $table) => DB::table($table)->where('company_id', $company);
        $today = TransportTime::today();
        [$dayFrom, $dayTo] = [CarbonImmutable::parse($today, TransportTime::TZ)->utc(), CarbonImmutable::parse($today, TransportTime::TZ)->addDay()->utc()];
        $soon = CarbonImmutable::parse($today)->addDays(L::DUE_DAYS)->toDateString();
        $vehicles = $q('tms_vehicles')->where('status', '!=', 'DISPOSED')->get(['id', 'reg_no', 'name', 'status', 'odometer_km']);
        $onTrip = $q('tms_trips')->where('status', 'STARTED')->distinct()->pluck('vehicle_id');
        $reg = $vehicles->pluck('reg_no', 'id');

        $papers = $q('tms_vehicle_papers')->where('is_current', true)->whereNotNull('expiry_date')->where('expiry_date', '<=', $soon)->whereIn('vehicle_id', $vehicles->pluck('id'))
            ->orderBy('expiry_date')->get(['vehicle_id', 'paper_type', 'expiry_date'])
            ->map(fn ($p) => ['reg_no' => $reg[$p->vehicle_id] ?? null, 'paper_type' => $p->paper_type, 'expiry_date' => $p->expiry_date, 'days_left' => L::daysLeft(new \DateTimeImmutable((string) $p->expiry_date))])->values();
        $licences = $q('tms_drivers')->where('active', true)->whereNotNull('licence_expiry')->where('licence_expiry', '<=', $soon)->orderBy('licence_expiry')->get(['name', 'licence_expiry'])
            ->map(fn ($d) => ['driver' => $d->name, 'expiry_date' => $d->licence_expiry, 'days_left' => L::daysLeft(new \DateTimeImmutable((string) $d->licence_expiry))])->values();
        $odo = $vehicles->pluck('odometer_km', 'id');
        $service = TmsServicePlan::query()->where('active', true)->whereIn('vehicle_id', $vehicles->pluck('id'))->get()
            ->map(function (TmsServicePlan $p) use ($odo, $reg): array {
                [$nextKm, $nextOn, $state] = TmsServicePlanResource::due($p, $odo[$p->vehicle_id] ?? null);

                return ['reg_no' => $reg[$p->vehicle_id] ?? null, 'name' => $p->name, 'next_km' => $nextKm, 'next_on' => $nextOn, 'state' => $state, 'odometer_km' => $odo[$p->vehicle_id] ?? null];
            })->whereIn('state', ['DUE', 'OVERDUE'])->sortBy(fn ($r) => $r['state'] === 'OVERDUE' ? 0 : 1)->values();
        $jobs = $q('tms_maintenance_bills')->where('status', 'OPEN')->orderBy('opened_at')->get(['job_no', 'vehicle_id', 'problem', 'opened_at'])
            ->map(fn ($j) => ['job_no' => $j->job_no, 'reg_no' => $reg[$j->vehicle_id] ?? null, 'problem' => $j->problem,
                'days' => (int) CarbonImmutable::parse($j->opened_at, 'UTC')->diffInDays(CarbonImmutable::now())])->values();
        $advances = $q('tms_advances')->where('status', 'OPEN')->selectRaw('count(*) as n, coalesce(sum(amount), 0) as s')->first();

        $monthFrom = CarbonImmutable::parse($today)->startOfMonth()->toDateString();
        $costs = collect(TransportCosts::byVehicle($monthFrom, $today));
        $month = ['from' => $monthFrom, 'to' => $today, 'km' => (int) $costs->sum('km'), 'total' => round((float) $costs->sum('total'), 2)];
        foreach (TransportCosts::KINDS as $k) {
            $month[$k] = round((float) $costs->sum($k), 2);
        }
        $month['per_km'] = $month['km'] > 0 ? round($month['total'] / $month['km'], 2) : null;

        return ApiResponse::ok([
            'fleet' => ['vehicles' => $vehicles->count(), 'available' => $vehicles->where('status', 'AVAILABLE')->whereNotIn('id', $onTrip)->count(),
                'on_trip' => $onTrip->count(), 'maintenance' => $vehicles->where('status', 'MAINTENANCE')->count(), 'inactive' => $vehicles->where('status', 'INACTIVE')->count()],
            'waiting' => [
                'requests' => $q('tms_requests')->where('status', 'PENDING')->count(),
                'trips_today' => $q('tms_trips')->where('status', '!=', 'CANCELLED')->where('planned_start_at', '>=', $dayFrom)->where('planned_start_at', '<', $dayTo)->count(),
                'meter_changes' => $q('tms_meter_changes')->where('status', 'PENDING')->count(),
                'rental_bills' => $q('tms_rental_bills')->where('status', 'DRAFT')->count(),
                'driver_pay' => $q('tms_driver_pays')->where('status', 'DRAFT')->count(),
                'advances' => (int) $advances->n, 'advance_amount' => round((float) $advances->s, 2),
                'fines' => $q('tms_fines')->where('status', 'UNPAID')->count(),
            ],
            'due' => ['papers' => $papers->take(10)->all(), 'papers_count' => $papers->count(), 'licences' => $licences->take(10)->all(), 'licences_count' => $licences->count(),
                'service' => $service->take(10)->all(), 'service_count' => $service->count(), 'jobs' => $jobs->take(10)->all(), 'jobs_count' => $jobs->count()],
            'month' => $month,
        ]);
    }

    /** @return array{0: string, 1: string} */
    private function span(Request $request): array
    {
        $this->allowEither('transport.manage', 'transport.view', 'transport.approve');
        $d = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']]);
        $today = TransportTime::today();
        $from = isset($d['from']) ? CarbonImmutable::parse($d['from'])->toDateString() : CarbonImmutable::parse($today)->startOfMonth()->toDateString();
        $to = isset($d['to']) ? CarbonImmutable::parse($d['to'])->toDateString() : $today;
        // A year at a time at most, so a report stays quick.
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 400) {
            $from = CarbonImmutable::parse($to)->subDays(400)->toDateString();
        }

        return [$from, $to];
    }
}
