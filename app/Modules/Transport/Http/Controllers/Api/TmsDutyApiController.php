<?php

declare(strict_types=1);

namespace App\Modules\Transport\Http\Controllers\Api;

use App\Modules\Transport\Models\TmsDuty;
use App\Modules\Transport\Models\TmsTrip;
use App\Modules\Transport\Support\TmsMeter;
use App\Modules\Transport\Support\TransportTime;
use App\Modules\Transport\Support\TripPay;
use App\Shared\Files\Models\FileAttachment;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use App\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Daily Duty (AnnotechERP 39, step 2; user, 2026-12-02): a rental vehicle's
 * driver starts his day with the odometer and its photo and ends it the same
 * way; the requests he carries in between have no km of their own. One day
 * per vehicle; the start never below the vehicle's last reading, the end
 * never below the start. When the day ends the vehicle's odometer moves on
 * and the driver's OT (outside the duty hours) and holiday pay are worked
 * out (TripPay::forDuty). The day's trips hang on it.
 *
 * `transport.manage` for any vehicle; `transport.trip` (the driver, step 5's
 * app) for his own.
 */
class TmsDutyApiController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $this->allowEither('transport.manage', 'transport.view', 'transport.trip');
        $day = $request->validate(['date' => ['nullable', 'date']])['date'] ?? TransportTime::today();
        $rows = TmsDuty::query()->whereDate('duty_date', $day)->orderBy('started_at')->get();

        return ApiResponse::ok(['date' => $day, 'rows' => $this->present($rows), 'vehicles' => $this->vehicles($day)]);
    }

    public function start(Request $request): JsonResponse
    {
        $this->allowEither('transport.manage', 'transport.trip');
        $company = app(TenantContext::class)->companyId();
        $d = $request->validate([
            'vehicle_id' => ['required', Rule::exists('tms_vehicles', 'id')->where('company_id', $company)->where('ownership', 'RENTAL')],
            'driver_id' => ['nullable', Rule::exists('tms_drivers', 'id')->where('company_id', $company)],
            'km' => ['required', 'integer', 'min:0', 'max:9999999'],
            'photo_id' => ['required', 'string', $this->photoRule()],
            'at' => ['nullable', 'date'],
        ], ['photo_id.required' => __('transport.trip.v.photo_required'), 'vehicle_id.exists' => __('transport.duty.v.rental_only')]);
        $vehicle = DB::table('tms_vehicles')->where('id', $d['vehicle_id'])->first(['odometer_km', 'driver_id', 'status']);
        $driver = ($d['driver_id'] ?? null) ?: $vehicle->driver_id;
        if (! $driver) {
            throw ValidationException::withMessages(['driver_id' => __('transport.trip.v.no_vehicle_driver')]);
        }
        $this->mayDrive($driver);
        // The same start sent again from a phone whose answer was lost.
        $replay = TmsDuty::query()->where('vehicle_id', $d['vehicle_id'])->where('start_km', (int) $d['km'])->where('start_photo_id', $d['photo_id'])->first();
        if ($replay) {
            return ApiResponse::ok($this->present(collect([$replay]))[0]);
        }
        if ($vehicle->status !== 'AVAILABLE') {
            throw ValidationException::withMessages(['vehicle_id' => __('transport.trip.v.vehicle_status', ['status' => __('transport.opt.vehicle_status.'.$vehicle->status)])]);
        }
        if ($vehicle->odometer_km !== null && (int) $d['km'] < (int) $vehicle->odometer_km) {
            throw ValidationException::withMessages(['km' => __('transport.trip.v.km_below_last', ['km' => number_format((int) $vehicle->odometer_km)])]);
        }
        $at = ! empty($d['at']) ? TransportTime::fromLocal($d['at']) : now();
        $day = TransportTime::local($at)->toDateString();
        if (TmsDuty::query()->where('vehicle_id', $d['vehicle_id'])->whereDate('duty_date', $day)->exists()) {
            throw ValidationException::withMessages(['vehicle_id' => __('transport.duty.v.already')]);
        }
        $duty = DB::transaction(function () use ($d, $driver, $at, $day): TmsDuty {
            $duty = TmsDuty::query()->create(['vehicle_id' => $d['vehicle_id'], 'driver_id' => $driver, 'duty_date' => $day, 'status' => 'OPEN',
                'start_km' => (int) $d['km'], 'start_photo_id' => $d['photo_id'], 'started_at' => $at, 'started_by' => $this->caller()->auditUserId()]);
            // The day's trips of the vehicle hang on it.
            $from = CarbonImmutable::parse($day, TransportTime::TZ)->utc();
            TmsTrip::query()->where('vehicle_id', $d['vehicle_id'])->whereNull('duty_id')->where('planned_start_at', '>=', $from)->where('planned_start_at', '<', $from->addDay())
                ->update(['duty_id' => $duty->id]);

            return $duty;
        });

        return ApiResponse::created($this->present(collect([$duty]))[0]);
    }

    public function end(Request $request, string $duty): JsonResponse
    {
        $this->allowEither('transport.manage', 'transport.trip');
        $row = TmsDuty::query()->find($duty);
        abort_if($row === null, 404);
        $this->mayDrive($row->driver_id);
        $d = $request->validate([
            'km' => ['required', 'integer', 'min:0', 'max:9999999'],
            'photo_id' => ['required', 'string', $this->photoRule()],
            'at' => ['nullable', 'date'],
        ], ['photo_id.required' => __('transport.trip.v.photo_required')]);
        if ($row->status === 'CLOSED' && $row->end_photo_id === $d['photo_id'] && (int) $row->end_km === (int) $d['km']) {
            return ApiResponse::ok($this->present(collect([$row]))[0]);
        }
        if ($row->status !== 'OPEN') {
            throw ValidationException::withMessages(['status' => __('transport.duty.v.closed')]);
        }
        if ((int) $d['km'] < (int) $row->start_km) {
            throw ValidationException::withMessages(['km' => __('transport.trip.v.km_below_start', ['km' => number_format((int) $row->start_km)])]);
        }
        $at = ! empty($d['at']) ? TransportTime::fromLocal($d['at']) : now();
        if ($at->lessThan($row->started_at)) {
            throw ValidationException::withMessages(['at' => __('transport.trip.v.end_after_start')]);
        }
        DB::transaction(function () use ($row, $d, $at): void {
            $row->fill(['status' => 'CLOSED', 'end_km' => (int) $d['km'], 'end_photo_id' => $d['photo_id'], 'ended_at' => $at, 'ended_by' => $this->caller()->auditUserId()]);
            $row->fill(TripPay::forDuty($row))->save();
            TmsMeter::bump($row->vehicle_id, (int) $d['km'], $row->started_at);
        });

        return ApiResponse::ok($this->present(collect([$row->fresh()]))[0]);
    }

    /** A driver (`transport.trip`) runs only his own day. */
    private function mayDrive(string $driverId): void
    {
        if ($this->caller()->can('transport.manage')) {
            return;
        }
        if (! in_array($driverId, \App\Modules\Transport\Support\TransportDriverApp::driverIds($this->caller()->auditUserId(), app(TenantContext::class)->companyId()), true)) {
            abort(403);
        }
    }

    private function photoRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            $ok = FileAttachment::query()->whereKey($value)->where('attachable_type', TmsPhotoApiController::TYPE)
                ->where('company_id', app(TenantContext::class)->companyId())->exists();
            if (! $ok) {
                $fail(__('transport.trip.v.photo_required'));
            }
        };
    }

    /** @return list<array<string, mixed>> the rental vehicles and whether each has begun the day */
    private function vehicles(string $day): array
    {
        $started = TmsDuty::query()->whereDate('duty_date', $day)->pluck('vehicle_id')->all();
        $company = app(TenantContext::class)->companyId();
        $drivers = DB::table('tms_drivers')->where('company_id', $company)->pluck('name', 'id');

        return DB::table('tms_vehicles')->where('company_id', $company)->where('ownership', 'RENTAL')->where('status', '!=', 'DISPOSED')->orderBy('reg_no')
            ->get(['id', 'reg_no', 'name', 'driver_id', 'odometer_km', 'status'])
            ->map(fn ($v) => ['id' => $v->id, 'reg_no' => $v->reg_no, 'name' => $v->name, 'driver_id' => $v->driver_id, 'driver' => $drivers[$v->driver_id] ?? null,
                'odometer_km' => $v->odometer_km, 'status' => $v->status, 'started' => in_array($v->id, $started, true)])->all();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, TmsDuty>  $rows
     * @return list<array<string, mixed>>
     */
    private function present($rows): array
    {
        $vehicles = DB::table('tms_vehicles')->whereIn('id', $rows->pluck('vehicle_id'))->get(['id', 'reg_no', 'name'])->keyBy('id');
        $drivers = DB::table('tms_drivers')->whereIn('id', $rows->pluck('driver_id'))->get(['id', 'name', 'phone', 'driver_type'])->keyBy('id');
        $trips = DB::table('tms_trips')->whereIn('duty_id', $rows->pluck('id'))->where('status', '!=', 'CANCELLED')->orderBy('planned_start_at')->get(['duty_id', 'trip_no', 'destination'])->groupBy('duty_id');
        $photo = fn (?string $id) => $id ? "/api/files/{$id}/download" : null;

        return $rows->map(fn (TmsDuty $r) => [
            'id' => $r->id, 'status' => $r->status, 'duty_date' => $r->duty_date?->format('Y-m-d'),
            'vehicle_id' => $r->vehicle_id, 'reg_no' => $vehicles[$r->vehicle_id]->reg_no ?? null, 'vehicle' => $vehicles[$r->vehicle_id]->name ?? null,
            'driver' => $drivers[$r->driver_id]->name ?? null, 'driver_phone' => $drivers[$r->driver_id]->phone ?? null,
            'started_at' => TransportTime::field($r->started_at), 'ended_at' => TransportTime::field($r->ended_at),
            'start_km' => $r->start_km, 'end_km' => $r->end_km, 'distance_km' => $r->end_km !== null ? $r->end_km - $r->start_km : null,
            'start_photo' => $photo($r->start_photo_id), 'end_photo' => $photo($r->end_photo_id),
            'trips' => ($trips[$r->id] ?? collect())->map(fn ($t) => $t->trip_no.($t->destination ? ' · '.$t->destination : ''))->all(),
            'holiday' => $r->holiday, 'duty_hours' => $r->duty_minutes ? round($r->duty_minutes / 60, 1) : null,
            'ot_hours' => $r->ot_minutes ? round($r->ot_minutes / 60, 2) : null, 'ot_amount' => $r->ot_amount, 'holiday_bill' => $r->holiday_bill, 'pay_total' => $r->pay_total,
            'no_setting' => $r->status === 'CLOSED' && $r->setting_id === null,
        ])->all();
    }
}
