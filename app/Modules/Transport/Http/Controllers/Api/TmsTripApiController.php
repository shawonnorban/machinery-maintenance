<?php

declare(strict_types=1);

namespace App\Modules\Transport\Http\Controllers\Api;

use App\Modules\Transport\Models\TmsDuty;
use App\Modules\Transport\Models\TmsRequest;
use App\Modules\Transport\Models\TmsTrip;
use App\Modules\Transport\Models\TmsTripExpense;
use App\Modules\Transport\Support\TransportNotices;
use App\Modules\Transport\Support\TmsMeter;
use App\Modules\Transport\Support\TransportTime;
use App\Modules\Transport\Support\TransportLedger;
use App\Modules\Transport\Support\TripCheck;
use App\Modules\Transport\Support\TripPay;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use App\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use App\Shared\Files\Models\FileAttachment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Modules\Notification\Support\NoticeRows;

/**
 * Trips (AnnotechERP 39, step 2; plan 39/01 §10.1; user, 2026-12-02). The
 * Transport admin approves waiting requests by giving them a vehicle — its
 * own driver goes with it, another only when he is absent — one request, or
 * several of the same day together, each picked up at its own point and going
 * to its own place. The trip starts at the first request's time and has no
 * "back by". TripCheck's errors stop it; its warnings come back first
 * (`needs_confirm`) and, confirmed, stay on the trip.
 *
 * An office vehicle's trip starts and ends with the odometer and its photo
 * (never below the vehicle's last reading; the end never below the start),
 * and on ending the driver's pay is worked out (TripPay). A rental vehicle's
 * trip only marks the time — its km and the driver's pay are the daily
 * duty's. Addressed by its number, TP-2612-0001.
 *
 * `transport.manage` does everything; `transport.trip` (a driver, step 5's
 * app) starts, ends and adds costs to his own trips.
 */
class TmsTripApiController extends ApiController
{
    public const EXPENSE_KINDS = ['TOLL', 'PARKING', 'FERRY', 'FUEL', 'OTHER'];

    public function index(Request $request): JsonResponse
    {
        $this->allowEither('transport.manage', 'transport.view', 'transport.trip');
        $f = $request->validate([
            'status' => ['nullable', 'string', 'max:200'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'vehicle' => ['nullable', 'string', 'max:32'],
        ]);
        $statuses = array_values(array_intersect(array_filter(explode(',', (string) ($f['status'] ?? ''))), ['SCHEDULED', 'STARTED', 'COMPLETED', 'CANCELLED']));
        $mine = ! $this->caller()->can('transport.manage') && ! $this->caller()->can('transport.view');
        $rows = TmsTrip::query()
            ->when(NoticeRows::of($request), fn ($q, $ids) => $q->whereIn('id', $ids)) // a notification's own record (?notice=)
            ->when($mine, fn ($q) => $q->whereIn('driver_id', $this->myDriverIds()))
            ->when($statuses !== [], fn ($q) => $q->whereIn('status', $statuses))
            ->when($f['from'] ?? null, fn ($q, $d) => $q->where('planned_start_at', '>=', TransportTime::fromLocal($d.' 00:00')))
            ->when($f['to'] ?? null, fn ($q, $d) => $q->where('planned_start_at', '<', TransportTime::fromLocal($d.' 00:00')->addDay()))
            ->when($f['vehicle'] ?? null, fn ($q, $reg) => $q->whereIn('vehicle_id', DB::table('tms_vehicles')->where('reg_no', $reg)->pluck('id')))
            ->orderByRaw("case status when 'STARTED' then 0 when 'SCHEDULED' then 1 else 2 end")
            ->orderByDesc('planned_start_at')->limit(1000)->get();

        return ApiResponse::ok($this->present($rows));
    }

    public function show(string $trip): JsonResponse
    {
        $row = $this->find($trip, read: true);
        $out = $this->present(collect([$row]))[0];
        $out['expenses'] = TmsTripExpense::query()->where('trip_id', $row->id)->orderBy('created_at')->get(['id', 'kind', 'amount', 'note'])->toArray();
        // The pickup list: who is picked up where and when, where each goes, and the phone to call.
        $requests = TmsRequest::query()->where('trip_id', $row->id)->orderBy('depart_at')->get();
        $names = DB::table('tms_request_passengers')->whereIn('request_id', $requests->pluck('id'))->orderBy('name')->get()->groupBy('request_id');
        $users = DB::table('users')->whereIn('id', $requests->pluck('requested_by')->filter())->pluck('name', 'id');
        $places = DB::table('tms_destinations')->whereIn('id', $requests->pluck('from_destination_id')->merge($requests->pluck('to_destination_id'))->filter())->pluck('name', 'id');
        $out['requests'] = $requests->map(fn (TmsRequest $r) => [
            'request_no' => $r->request_no, 'status' => $r->status, 'passengers' => $r->passengers, 'purpose' => $r->purpose,
            'depart_at' => TransportTime::field($r->depart_at), 'return_at' => TransportTime::field($r->return_at),
            'pickup' => $r->from_destination_id ? ($places[$r->from_destination_id] ?? '') : (string) $r->from_place,
            'to' => $r->to_destination_id ? ($places[$r->to_destination_id] ?? '') : (string) $r->to_place,
            'requested_by' => $users[$r->requested_by] ?? null, 'contact_phone' => $r->contact_phone,
            'names' => ($names[$r->id] ?? collect())->pluck('name')->all(),
        ])->all();

        return ApiResponse::ok($out);
    }

    /** What giving this vehicle (and driver) would run into — for the form's live hints. */
    public function check(Request $request): JsonResponse
    {
        $this->allow('transport.trip.approve');
        $d = $request->validate([
            'vehicle_id' => ['required', 'string'], 'driver_id' => ['nullable', 'string'],
            'planned_start_at' => ['required', 'date'], 'passengers' => ['nullable', 'integer', 'min:0'],
        ]);
        $driver = ($d['driver_id'] ?? null) ?: DB::table('tms_vehicles')->where('id', $d['vehicle_id'])->value('driver_id');
        if (! $driver) {
            return ApiResponse::ok(['errors' => ['driver_id' => __('transport.trip.v.no_vehicle_driver')], 'warnings' => []]);
        }

        return ApiResponse::ok(TripCheck::run(app(TenantContext::class)->companyId(), $d['vehicle_id'], $driver,
            TransportTime::fromLocal($d['planned_start_at']), (int) ($d['passengers'] ?? 0)));
    }

    /** Approve waiting requests by giving them a vehicle (and its driver): the trip. */
    public function store(Request $request): JsonResponse
    {
        $this->allow('transport.trip.approve');
        $company = app(TenantContext::class)->companyId();
        $d = $request->validate([
            'request_nos' => ['required', 'array', 'min:1'], 'request_nos.*' => ['string'],
            'vehicle_id' => ['required', Rule::exists('tms_vehicles', 'id')->where('company_id', $company)],
            'driver_id' => ['nullable', Rule::exists('tms_drivers', 'id')->where('company_id', $company)],
            'remarks' => ['nullable', 'string', 'max:2000'], 'confirm' => ['nullable', 'boolean'],
        ]);
        $requests = TmsRequest::query()->whereIn('request_no', array_unique($d['request_nos']))->orderBy('depart_at')->get();
        if ($requests->count() !== count(array_unique($d['request_nos']))) {
            throw ValidationException::withMessages(['request_nos' => __('transport.trip.v.no_request')]);
        }
        if ($requests->contains(fn (TmsRequest $r) => $r->status !== 'PENDING')) {
            throw ValidationException::withMessages(['request_nos' => __('transport.req.v.not_pending')]);
        }
        // Together only on the same day; the destinations may differ (user, 2026-12-02).
        $days = $requests->map(fn (TmsRequest $r) => TransportTime::local($r->depart_at)->toDateString())->unique();
        if ($days->count() > 1) {
            throw ValidationException::withMessages(['request_nos' => __('transport.trip.v.merge_mismatch')]);
        }
        // The vehicle's own driver, unless another is given in his place.
        $driver = ($d['driver_id'] ?? null) ?: DB::table('tms_vehicles')->where('id', $d['vehicle_id'])->value('driver_id');
        if (! $driver) {
            throw ValidationException::withMessages(['driver_id' => __('transport.trip.v.no_vehicle_driver')]);
        }
        $start = CarbonImmutable::instance($requests->min('depart_at'));
        $passengers = (int) $requests->sum('passengers');

        $check = TripCheck::run($company, $d['vehicle_id'], $driver, $start, $passengers);
        if ($check['errors'] !== []) {
            throw ValidationException::withMessages($check['errors']);
        }
        if ($check['warnings'] !== [] && ! ($d['confirm'] ?? false)) {
            return ApiResponse::ok(['needs_confirm' => true, 'warnings' => $check['warnings']]);
        }
        $user = $this->caller()->auditUserId();
        $trip = DB::transaction(function () use ($d, $requests, $driver, $start, $passengers, $check, $user): TmsTrip {
            $trip = TmsTrip::query()->create([
                'trip_no' => TransportTime::next(TmsTrip::class, 'trip_no', 'TP'), 'vehicle_id' => $d['vehicle_id'], 'driver_id' => $driver,
                'duty_id' => self::dutyOf($d['vehicle_id'], $start), 'kind' => 'REQUEST',
                'destination' => TransportNotices::destinations($requests), 'planned_start_at' => $start, 'planned_end_at' => null, 'passengers' => $passengers,
                'status' => 'SCHEDULED', 'warnings' => $check['warnings'] ?: null, 'remarks' => $d['remarks'] ?? null, 'created_by' => $user,
            ]);
            TmsRequest::query()->whereKey($requests->pluck('id'))->update(['status' => 'ASSIGNED', 'trip_id' => $trip->id, 'decided_by' => $user, 'decided_at' => now()]);

            return $trip;
        });
        TransportNotices::assigned($trip, $user);

        return ApiResponse::created($this->present(collect([$trip->fresh()]))[0]);
    }

    /** Change a scheduled trip's vehicle or driver — checked again. */
    public function update(Request $request, string $trip): JsonResponse
    {
        $this->allow('transport.trip.approve');
        $row = $this->find($trip);
        $company = app(TenantContext::class)->companyId();
        $d = $request->validate([
            'vehicle_id' => ['sometimes', Rule::exists('tms_vehicles', 'id')->where('company_id', $company)],
            'driver_id' => ['nullable', Rule::exists('tms_drivers', 'id')->where('company_id', $company)],
            'remarks' => ['nullable', 'string', 'max:2000'], 'confirm' => ['nullable', 'boolean'],
        ]);
        if ($row->status !== 'SCHEDULED') {
            throw ValidationException::withMessages(['status' => __('transport.trip.v.not_scheduled')]);
        }
        $vehicle = $d['vehicle_id'] ?? $row->vehicle_id;
        $driver = ($d['driver_id'] ?? null) ?: (isset($d['vehicle_id']) ? DB::table('tms_vehicles')->where('id', $vehicle)->value('driver_id') : $row->driver_id);
        if (! $driver) {
            throw ValidationException::withMessages(['driver_id' => __('transport.trip.v.no_vehicle_driver')]);
        }
        $check = TripCheck::run($company, $vehicle, $driver, CarbonImmutable::instance($row->planned_start_at), (int) $row->passengers);
        if ($check['errors'] !== []) {
            throw ValidationException::withMessages($check['errors']);
        }
        if ($check['warnings'] !== [] && ! ($d['confirm'] ?? false)) {
            return ApiResponse::ok(['needs_confirm' => true, 'warnings' => $check['warnings']]);
        }
        $changed = $vehicle !== $row->vehicle_id || $driver !== $row->driver_id;
        // Another driver must accept it afresh.
        if ($driver !== $row->driver_id) {
            $row->fill(['accepted_at' => null, 'accepted_by' => null]);
        }
        $row->update(['vehicle_id' => $vehicle, 'driver_id' => $driver, 'duty_id' => self::dutyOf($vehicle, CarbonImmutable::instance($row->planned_start_at)),
            'warnings' => $check['warnings'] ?: null, 'remarks' => array_key_exists('remarks', $d) ? $d['remarks'] : $row->remarks]);
        if ($changed) {
            TransportNotices::assigned($row, $this->caller()->auditUserId());
        }

        return ApiResponse::ok($this->present(collect([$row->fresh()]))[0]);
    }

    /** An office vehicle's trip starts with the odometer and its photo; a rental vehicle's only marks the time. */
    public function start(Request $request, string $trip): JsonResponse
    {
        $row = $this->find($trip, driverMay: true);
        $own = $this->ownVehicle($row);
        $d = $request->validate([
            'km' => [$own ? 'required' : 'nullable', 'integer', 'min:0', 'max:9999999'],
            'photo_id' => [$own ? 'required' : 'nullable', 'string', $this->photoRule()],
            'at' => ['nullable', 'date'],
        ], ['photo_id.required' => __('transport.trip.v.photo_required')]);
        // The same start sent again from a phone whose answer was lost.
        if ($row->status === 'STARTED' && ($own ? $row->start_photo_id === ($d['photo_id'] ?? null) : $row->started_by === $this->caller()->auditUserId())) {
            return ApiResponse::ok($this->present(collect([$row]))[0]);
        }
        if ($row->status !== 'SCHEDULED') {
            throw ValidationException::withMessages(['status' => __('transport.trip.v.not_scheduled')]);
        }
        $vehicle = DB::table('tms_vehicles')->where('id', $row->vehicle_id)->first(['odometer_km', 'status']);
        if ($vehicle->status === 'MAINTENANCE') {
            throw ValidationException::withMessages(['km' => __('transport.trip.v.vehicle_status', ['status' => __('transport.opt.vehicle_status.MAINTENANCE')])]);
        }
        if ($own && $vehicle->odometer_km !== null && (int) $d['km'] < (int) $vehicle->odometer_km) {
            throw ValidationException::withMessages(['km' => __('transport.trip.v.km_below_last', ['km' => number_format((int) $vehicle->odometer_km)])]);
        }
        $at = ! empty($d['at']) ? TransportTime::fromLocal($d['at']) : now();
        DB::transaction(function () use ($row, $d, $at, $own): void {
            $row->update(['status' => 'STARTED', 'start_km' => $own ? (int) $d['km'] : null, 'start_photo_id' => $own ? $d['photo_id'] : null,
                'started_at' => $at, 'started_by' => $this->caller()->auditUserId(),
                // Started without accepting first: starting accepts it.
                'accepted_at' => $row->accepted_at ?? $at, 'accepted_by' => $row->accepted_by ?? $this->caller()->auditUserId()]);
            TmsRequest::query()->where('trip_id', $row->id)->where('status', 'ASSIGNED')->update(['status' => 'IN_PROGRESS']);
        });
        TransportNotices::driverStep($row->fresh(), 'TMS_TRIP_STARTED', $this->caller()->auditUserId());

        return ApiResponse::ok($this->present(collect([$row->fresh()]))[0]);
    }

    /**
     * The driver accepts the trip he is given (user, 2026-12-03); the people
     * who asked for it hear that he has, with his phone. Sent again, it
     * answers the same.
     */
    public function accept(string $trip): JsonResponse
    {
        $row = $this->find($trip, driverMay: true);
        if ($row->accepted_at === null) {
            if ($row->status !== 'SCHEDULED') {
                throw ValidationException::withMessages(['status' => __('transport.trip.v.not_scheduled')]);
            }
            $row->update(['accepted_at' => now(), 'accepted_by' => $this->caller()->auditUserId()]);
            TransportNotices::driverStep($row, 'TMS_TRIP_ACCEPTED', $this->caller()->auditUserId());
        }

        return ApiResponse::ok($this->present(collect([$row->fresh()]))[0]);
    }

    /** An office vehicle's trip ends with the odometer and its photo, and the driver's pay is worked out; a rental vehicle's only marks the time. */
    public function complete(Request $request, string $trip): JsonResponse
    {
        $row = $this->find($trip, driverMay: true);
        $own = $this->ownVehicle($row);
        $d = $request->validate([
            'km' => [$own ? 'required' : 'nullable', 'integer', 'min:0', 'max:9999999'],
            'photo_id' => [$own ? 'required' : 'nullable', 'string', $this->photoRule()],
            'at' => ['nullable', 'date'],
        ], ['photo_id.required' => __('transport.trip.v.photo_required')]);
        if ($row->status === 'COMPLETED' && ($own ? $row->end_photo_id === ($d['photo_id'] ?? null) : $row->ended_by === $this->caller()->auditUserId())) {
            return ApiResponse::ok($this->present(collect([$row]))[0]);
        }
        if ($row->status !== 'STARTED') {
            throw ValidationException::withMessages(['status' => __('transport.trip.v.not_started')]);
        }
        if ($own && (int) $d['km'] < (int) $row->start_km) {
            throw ValidationException::withMessages(['km' => __('transport.trip.v.km_below_start', ['km' => number_format((int) $row->start_km)])]);
        }
        $at = ! empty($d['at']) ? TransportTime::fromLocal($d['at']) : now();
        if ($at->lessThan($row->started_at)) {
            throw ValidationException::withMessages(['at' => __('transport.trip.v.end_after_start')]);
        }
        DB::transaction(function () use ($row, $d, $at, $own): void {
            $row->fill(['status' => 'COMPLETED', 'end_km' => $own ? (int) $d['km'] : null, 'end_photo_id' => $own ? $d['photo_id'] : null,
                'ended_at' => $at, 'ended_by' => $this->caller()->auditUserId()]);
            if ($own) {
                $row->fill(TripPay::for($row));
            }
            $row->save();
            TmsRequest::query()->where('trip_id', $row->id)->whereIn('status', ['ASSIGNED', 'IN_PROGRESS'])->update(['status' => 'COMPLETED']);
            if ($own) {
                TmsMeter::bump($row->vehicle_id, (int) $d['km'], $row->started_at);
            }
        });

        return ApiResponse::ok($this->present(collect([$row->fresh()]))[0]);
    }

    /** Call off a scheduled trip; its requests wait again for another vehicle. */
    public function cancel(Request $request, string $trip): JsonResponse
    {
        $this->allow('transport.trip.approve');
        $row = $this->find($trip);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'];
        if ($row->status !== 'SCHEDULED') {
            throw ValidationException::withMessages(['status' => __('transport.trip.v.not_scheduled')]);
        }
        DB::transaction(function () use ($row, $reason): void {
            $row->update(['status' => 'CANCELLED', 'cancel_reason' => $reason]);
            TmsRequest::query()->where('trip_id', $row->id)->where('status', 'ASSIGNED')->update(['status' => 'PENDING', 'trip_id' => null, 'decided_by' => null, 'decided_at' => null]);
        });

        return ApiResponse::ok($this->present(collect([$row->fresh()]))[0]);
    }

    /** A request's people did not come: it leaves the trip, and a trip left empty is called off (§9 #10). */
    public function noShow(string $trip, string $requestNo): JsonResponse
    {
        $row = $this->find($trip, driverMay: true);
        if ($row->status !== 'SCHEDULED') {
            throw ValidationException::withMessages(['status' => __('transport.trip.v.not_scheduled')]);
        }
        $req = TmsRequest::query()->where('trip_id', $row->id)->where('request_no', $requestNo)->first();
        abort_if($req === null, 404);
        DB::transaction(function () use ($req, $row): void {
            $req->update(['status' => 'NO_SHOW', 'reason' => __('transport.trip.no_show_reason')]);
            TmsRequestApiController::settleTrip($row->id, 'transport.trip.left_empty');
        });

        return ApiResponse::ok($this->present(collect([$row->fresh()]))[0]);
    }

    public function addExpense(Request $request, string $trip): JsonResponse
    {
        $row = $this->find($trip, driverMay: true);
        $d = $request->validate(['kind' => ['required', Rule::in(self::EXPENSE_KINDS)], 'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999'], 'note' => ['nullable', 'string', 'max:255'],
            'receipt_photo_id' => ['nullable', 'string', $this->photoRule()], 'client_ref' => ['nullable', 'string', 'max:64']]);
        // Sent again from a phone whose answer was lost: taken once.
        $same = ! empty($d['client_ref']) ? TmsTripExpense::query()->where('client_ref', $d['client_ref'])->first() : null;
        if ($same === null) {
            if (! in_array($row->status, ['STARTED', 'COMPLETED'], true)) {
                throw ValidationException::withMessages(['status' => __('transport.trip.v.expense_when')]);
            }
            $same = TmsTripExpense::query()->create(['trip_id' => $row->id, 'kind' => $d['kind'], 'amount' => $d['amount'], 'note' => $d['note'] ?? null,
                'receipt_photo_id' => $d['receipt_photo_id'] ?? null, 'client_ref' => $d['client_ref'] ?? null, 'created_by' => $this->caller()->auditUserId()]);
            TransportLedger::tripExpense($same);
        }

        return ApiResponse::created(['id' => $same->id, 'kind' => $same->kind, 'amount' => $same->amount, 'note' => $same->note, 'receipt_photo_id' => $same->receipt_photo_id]);
    }

    public function removeExpense(string $trip, string $expense): JsonResponse
    {
        $this->allow('transport.edit');
        $row = $this->find($trip);
        $e = TmsTripExpense::query()->where('trip_id', $row->id)->whereKey($expense)->first();
        if ($e) {
            TransportLedger::tripExpense($e, gone: true);
            $e->delete();
        }

        return ApiResponse::noContent();
    }

    /** An office (own) vehicle runs trip by trip; a rental vehicle by the day (user, 2026-12-02). */
    private function ownVehicle(TmsTrip $trip): bool
    {
        return DB::table('tms_vehicles')->where('id', $trip->vehicle_id)->value('ownership') !== 'RENTAL';
    }

    /** A photo stored for this company as an odometer photo. */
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

    /** The rental vehicle's open day on the trip's day, if it has begun. */
    public static function dutyOf(string $vehicleId, CarbonImmutable $start): ?string
    {
        return TmsDuty::query()->where('vehicle_id', $vehicleId)->whereDate('duty_date', TransportTime::local($start)->toDateString())->value('id');
    }

    /** @return list<string> the driver records of the signed-in user (a company driver with a login) */
    private function myDriverIds(): array
    {
        return \App\Modules\Transport\Support\TransportDriverApp::driverIds($this->caller()->auditUserId(), app(TenantContext::class)->companyId());
    }

    private function find(string $no, bool $driverMay = false, bool $read = false): TmsTrip
    {
        if ($read) {
            $this->allowEither('transport.manage', 'transport.view', 'transport.trip');
        } elseif ($driverMay) {
            $this->allowEither('transport.manage', 'transport.trip');
        } else {
            $this->allowEither('transport.manage', 'transport.trip.approve', 'transport.edit');
        }
        $row = TmsTrip::query()->where('trip_no', $no)->first();
        abort_if($row === null, 404);
        $boss = $this->caller()->can('transport.manage') || $this->caller()->can('transport.trip.approve') || ($read && $this->caller()->can('transport.view'));
        if (! $boss && ! in_array($row->driver_id, $this->myDriverIds(), true)) {
            abort(404);
        }

        return $row;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, TmsTrip>  $rows
     * @return list<array<string, mixed>>
     */
    private function present($rows): array
    {
        $vehicles = DB::table('tms_vehicles')->whereIn('id', $rows->pluck('vehicle_id')->unique())->get(['id', 'reg_no', 'name', 'seats', 'ownership'])->keyBy('id');
        $drivers = DB::table('tms_drivers')->whereIn('id', $rows->pluck('driver_id')->unique())->get(['id', 'name', 'phone', 'driver_type', 'driver_code'])->keyBy('id');
        $requests = DB::table('tms_requests')->whereIn('trip_id', $rows->pluck('id'))->whereNotIn('status', ['CANCELLED', 'NO_SHOW'])->orderBy('request_no')->get(['trip_id', 'request_no'])->groupBy('trip_id');
        $costs = DB::table('tms_trip_expenses')->whereIn('trip_id', $rows->pluck('id'))->groupBy('trip_id')->selectRaw('trip_id, sum(amount) as total')->pluck('total', 'trip_id');

        return $rows->map(function (TmsTrip $t) use ($vehicles, $drivers, $requests, $costs): array {
            $v = $vehicles[$t->vehicle_id] ?? null;
            $dr = $drivers[$t->driver_id] ?? null;

            return [
                'id' => $t->id, 'trip_no' => $t->trip_no, 'status' => $t->status, 'kind' => $t->kind, 'destination' => $t->destination,
                'vehicle_id' => $t->vehicle_id, 'reg_no' => $v?->reg_no, 'vehicle' => $v?->name, 'seats' => $v?->seats, 'ownership' => $v?->ownership,
                'by_day' => $v?->ownership === 'RENTAL', 'duty_id' => $t->duty_id,
                'start_photo' => $t->start_photo_id ? "/api/files/{$t->start_photo_id}/download" : null, 'end_photo' => $t->end_photo_id ? "/api/files/{$t->end_photo_id}/download" : null,
                'driver_id' => $t->driver_id, 'driver' => $dr?->name, 'driver_phone' => $dr?->phone, 'driver_type' => $dr?->driver_type,
                'planned_start_at' => TransportTime::field($t->planned_start_at), 'planned_end_at' => TransportTime::field($t->planned_end_at),
                'day' => TransportTime::local($t->planned_start_at)->toDateString(),
                'accepted_at' => TransportTime::field($t->accepted_at), 'started_at' => TransportTime::field($t->started_at), 'ended_at' => TransportTime::field($t->ended_at),
                'start_km' => $t->start_km, 'end_km' => $t->end_km, 'distance_km' => $t->end_km !== null && $t->start_km !== null ? $t->end_km - $t->start_km : null,
                'passengers' => $t->passengers, 'request_nos' => ($requests[$t->id] ?? collect())->pluck('request_no')->all(),
                'warnings' => $t->warnings ?? [], 'holiday' => $t->holiday, 'duty_minutes' => $t->duty_minutes,
                'duty_hours' => $t->duty_minutes ? round($t->duty_minutes / 60, 1) : null,
                'night_bill' => $t->night_bill, 'holiday_bill' => $t->holiday_bill, 'ot_minutes' => $t->ot_minutes,
                'ot_hours' => $t->ot_minutes ? round($t->ot_minutes / 60, 2) : null, 'ot_amount' => $t->ot_amount, 'pay_total' => $t->pay_total,
                'no_setting' => $t->status === 'COMPLETED' && $t->setting_id === null,
                'expenses_total' => (string) ($costs[$t->id] ?? '0'), 'cancel_reason' => $t->cancel_reason, 'remarks' => $t->remarks,
            ];
        })->all();
    }
}
