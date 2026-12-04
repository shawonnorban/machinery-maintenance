<?php

declare(strict_types=1);

namespace App\Modules\Transport\Http\Controllers\Api;

use App\Modules\Platform\Support\LicensedModules;
use App\Modules\Transport\Models\TmsRequest;
use App\Modules\Transport\Models\TmsRequestPassenger;
use App\Modules\Transport\Models\TmsTrip;
use App\Modules\Transport\Support\TransportNotices;
use App\Modules\Transport\Support\TransportTime;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Modules\Notification\Support\NoticeRows;

/**
 * Transport requests (AnnotechERP 39, step 2). An employee raises one —
 * his pickup point, where to, one way or round, when, who travels, the phone
 * the driver calls, and why — and it goes straight to the Transport admin
 * (user, 2026-12-02: no department head; each person is picked up at his own
 * point, as the WhatsApp group does it today). Addressed by its number, TR-2612-0001.
 * `transport.request` raises and sees one's own and may cancel them before
 * the trip starts; `transport.manage` sees every request and may refuse one.
 * Giving a vehicle and a driver is the Trips controller's.
 */
class TmsRequestApiController extends ApiController
{
    public const STATUSES = ['PENDING', 'ASSIGNED', 'IN_PROGRESS', 'COMPLETED', 'REJECTED', 'CANCELLED', 'NO_SHOW'];

    public function index(Request $request): JsonResponse
    {
        $this->anyUser();
        $f = $request->validate([
            'scope' => ['nullable', Rule::in(['mine', 'all'])],
            'status' => ['nullable', 'string', 'max:200'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $all = ($f['scope'] ?? 'mine') === 'all';
        if ($all) {
            $this->allowEither('transport.manage', 'transport.trip.approve');
        }
        $statuses = array_values(array_intersect(array_filter(explode(',', (string) ($f['status'] ?? ''))), self::STATUSES));
        $rows = TmsRequest::query()
            ->when(NoticeRows::of($request), fn ($q, $ids) => $q->whereIn('id', $ids)) // a notification's own record (?notice=)
            ->when(! $all, fn ($q) => $q->where('requested_by', $this->caller()->auditUserId()))
            ->when($statuses !== [], fn ($q) => $q->whereIn('status', $statuses))
            ->when($f['from'] ?? null, fn ($q, $d) => $q->where('depart_at', '>=', TransportTime::fromLocal($d.' 00:00')))
            ->when($f['to'] ?? null, fn ($q, $d) => $q->where('depart_at', '<', TransportTime::fromLocal($d.' 00:00')->addDay()))
            ->orderByRaw("case status when 'PENDING' then 0 when 'ASSIGNED' then 1 when 'IN_PROGRESS' then 2 else 3 end")
            ->orderBy('depart_at')->limit(1000)->get();

        return ApiResponse::ok($this->present($rows));
    }

    public function show(string $no): JsonResponse
    {
        $row = $this->find($no);

        return ApiResponse::ok($this->present(collect([$row]))[0]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->anyUser();
        $company = app(TenantContext::class)->companyId();
        $own = fn (string $table) => Rule::exists($table, 'id')->where('company_id', $company);
        $data = $request->validate([
            // The pickup point is written, never picked — it can be anywhere (user, 2026-12-02).
            'from_place' => ['nullable', 'string', 'max:255'],
            'to_destination_id' => ['nullable', $own('tms_destinations')],
            'to_place' => ['nullable', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:32'],
            'trip_kind' => ['required', Rule::in(['ONE_WAY', 'ROUND'])],
            // The day and the starting time, as people write them ("Date: 30/Nov, Starting time: 7:30").
            'depart_date' => ['required_without:depart_at', 'nullable', 'date'],
            'depart_time' => ['required_without:depart_at', 'nullable', 'date_format:H:i'],
            'depart_at' => ['nullable', 'date'],
            'passenger_ids' => ['nullable', 'string', 'max:8000'],
            'extra_passengers' => ['nullable', 'integer', 'min:0', 'max:200'],
            // The requester travels too (the app's "Me"), whether or not he is in HR.
            'with_me' => ['nullable', 'boolean'],
            'purpose' => ['required', 'string', 'max:2000'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);
        if (! filled($data['from_place'] ?? null)) {
            throw ValidationException::withMessages(['from_place' => __('transport.req.v.from_required')]);
        }
        if (empty($data['to_destination_id']) && ! filled($data['to_place'] ?? null)) {
            throw ValidationException::withMessages(['to_destination_id' => __('transport.req.v.to_required')]);
        }
        $depart = TransportTime::fromLocal(! empty($data['depart_date']) ? $data['depart_date'].' '.$data['depart_time'] : $data['depart_at']);
        if ($depart->lessThan(now()->subHour())) {
            throw ValidationException::withMessages(['depart_at' => __('transport.req.v.past')]);
        }
        $user = $this->caller()->auditUserId();
        $me = TransportTime::employeeOf($user, $company);
        $ids = array_values(array_unique(array_filter(explode(',', (string) ($data['passenger_ids'] ?? '')))));
        $people = DB::table('hr_employees')->where('company_id', $company)->whereIn('id', $ids)->get(['id', 'name', 'mobile']);
        // With nobody named, the requester travels; so does he when he says so (by HR record, else by his login's name).
        $self = $me ? (object) ['id' => $me->id, 'name' => $me->name, 'mobile' => $me->mobile] : null;
        if (! empty($data['with_me']) && ! $people->contains(fn ($p) => $me && $p->id === $me->id)) {
            $self ??= (object) ['id' => null, 'name' => (string) DB::table('users')->where('id', $user)->value('name'), 'mobile' => DB::table('users')->where('id', $user)->value('phone')];
            $people->prepend($self);
        } elseif ($people->isEmpty() && $self && (int) ($data['extra_passengers'] ?? 0) === 0) {
            $people = collect([$self]);
        }
        $count = max(1, $people->count() + (int) ($data['extra_passengers'] ?? 0));

        $row = DB::transaction(function () use ($data, $depart, $user, $me, $people, $count): TmsRequest {
            $row = TmsRequest::query()->create([
                'request_no' => TransportTime::next(TmsRequest::class, 'request_no', 'TR'), 'requested_by' => $user, 'employee_id' => $me?->id,
                // The phone the driver calls: as given, else the requester's own.
                'contact_phone' => $data['contact_phone'] ?? ($me?->mobile ?: DB::table('users')->where('id', $user)->value('phone')),
                'from_place' => trim((string) $data['from_place']),
                'to_destination_id' => $data['to_destination_id'] ?? null, 'to_place' => $data['to_place'] ?? null,
                'trip_kind' => $data['trip_kind'], 'depart_at' => $depart, 'return_at' => null,
                'passengers' => $count, 'purpose' => $data['purpose'], 'remarks' => $data['remarks'] ?? null, 'status' => 'PENDING',
            ]);
            foreach ($people as $p) {
                TmsRequestPassenger::query()->create(['request_id' => $row->id, 'employee_id' => $p->id, 'name' => $p->name, 'phone' => $p->mobile]);
            }

            return $row;
        });
        TransportNotices::newRequest($row, $user);

        return ApiResponse::created($this->present(collect([$row]))[0]);
    }

    /** The requester (before the trip starts) or a Transport admin calls it off. */
    public function cancel(Request $request, string $no): JsonResponse
    {
        $row = $this->find($no);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:1000']])['reason'] ?? null;
        $manager = $this->caller()->can('transport.trip.approve');
        if (! $manager && $row->requested_by !== $this->caller()->auditUserId()) {
            abort(403);
        }
        if (! in_array($row->status, ['PENDING', 'ASSIGNED'], true)) {
            throw ValidationException::withMessages(['status' => __('transport.req.v.cannot_cancel')]);
        }
        DB::transaction(function () use ($row, $reason): void {
            $trip = $row->trip_id;
            $row->update(['status' => 'CANCELLED', 'reason' => $reason, 'trip_id' => null, 'decided_by' => $this->caller()->auditUserId(), 'decided_at' => now()]);
            self::settleTrip($trip, 'transport.trip.left_empty');
        });

        return ApiResponse::ok($this->present(collect([$row->fresh()]))[0]);
    }

    /** A Transport admin refuses a waiting request, with the reason. */
    public function reject(Request $request, string $no): JsonResponse
    {
        // Approving or refusing a request is the trip approver's (2026-12-03: HR Head), not every Transport entry.
        $this->allow('transport.trip.approve');
        $row = $this->find($no);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'];
        if ($row->status !== 'PENDING') {
            throw ValidationException::withMessages(['status' => __('transport.req.v.not_pending')]);
        }
        $row->update(['status' => 'REJECTED', 'reason' => $reason, 'decided_by' => $this->caller()->auditUserId(), 'decided_at' => now()]);
        TransportNotices::refused($row, 'TMS_REQUEST_REJECTED', $this->caller()->auditUserId());

        return ApiResponse::ok($this->present(collect([$row->fresh()]))[0]);
    }

    /** Everyone of the company may ask for a vehicle (user, 2026-12-02); who gets one is the Transport admin's. */
    private function anyUser(): void
    {
        if ($this->caller()->isMachine() || ! $this->caller()->auditUserId()) {
            abort(403);
        }
        // Only where the platform has switched Transport on for the company.
        abort_unless(LicensedModules::isEnabled((string) app(TenantContext::class)->companyId(), 'TRANSPORT'), 403);
    }

    /** A trip left with no request of its own is cancelled. */
    public static function settleTrip(?string $tripId, string $reasonKey): void
    {
        if (! $tripId) {
            return;
        }
        $left = TmsRequest::query()->where('trip_id', $tripId)->whereNotIn('status', ['CANCELLED', 'REJECTED', 'NO_SHOW'])->sum('passengers');
        $trip = TmsTrip::query()->find($tripId);
        if (! $trip || $trip->status !== 'SCHEDULED') {
            return;
        }
        $left > 0 ? $trip->update(['passengers' => $left]) : $trip->update(['status' => 'CANCELLED', 'cancel_reason' => __($reasonKey)]);
    }

    /** A raw (UTC) time column, as the screens read it. */
    private static function at(?string $value): ?string
    {
        return $value ? TransportTime::field(\Carbon\CarbonImmutable::parse($value, 'UTC')) : null;
    }

    private function find(string $no): TmsRequest
    {
        $this->anyUser();
        $row = TmsRequest::query()->where('request_no', $no)->first();
        abort_if($row === null, 404);
        if (! $this->caller()->can('transport.manage') && ! $this->caller()->can('transport.trip.approve') && $row->requested_by !== $this->caller()->auditUserId()) {
            abort(404);
        }

        return $row;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, TmsRequest>  $rows
     * @return list<array<string, mixed>>
     */
    private function present($rows): array
    {
        $ids = $rows->pluck('id')->all();
        $passengers = DB::table('tms_request_passengers')->whereIn('request_id', $ids)->orderBy('name')->get()->groupBy('request_id');
        $destinations = DB::table('tms_destinations')->whereIn('id', $rows->pluck('from_destination_id')->merge($rows->pluck('to_destination_id'))->filter()->unique())->pluck('name', 'id');
        $users = DB::table('users')->whereIn('id', $rows->pluck('requested_by')->merge($rows->pluck('decided_by'))->filter()->unique())->pluck('name', 'id');
        $trips = DB::table('tms_trips as t')->join('tms_vehicles as v', 'v.id', '=', 't.vehicle_id')->join('tms_drivers as d', 'd.id', '=', 't.driver_id')
            ->whereIn('t.id', $rows->pluck('trip_id')->filter()->unique())->get(['t.id', 't.trip_no', 't.status', 't.accepted_at', 't.started_at', 't.ended_at', 'v.reg_no', 'v.name as vehicle', 'd.name as driver', 'd.phone as driver_phone'])->keyBy('id');
        $factory = __('transport.req.factory');

        return $rows->map(function (TmsRequest $r) use ($passengers, $destinations, $users, $trips, $factory): array {
            $trip = $r->trip_id ? ($trips[$r->trip_id] ?? null) : null;
            $from = $r->from_destination_id ? ($destinations[$r->from_destination_id] ?? '') : ($r->from_place ?: $factory);
            $to = $r->to_destination_id ? ($destinations[$r->to_destination_id] ?? '') : (string) $r->to_place;

            return [
                'id' => $r->id, 'request_no' => $r->request_no, 'status' => $r->status, 'trip_kind' => $r->trip_kind,
                'from' => $from, 'to' => $to, 'route' => "{$from} → {$to}",
                'to_destination_id' => $r->to_destination_id, 'to_key' => $r->to_destination_id ?: mb_strtolower(trim((string) $r->to_place)),
                'depart_at' => TransportTime::field($r->depart_at), 'return_at' => TransportTime::field($r->return_at),
                'depart_day' => TransportTime::local($r->depart_at)->toDateString(),
                'passengers' => $r->passengers, 'passenger_names' => ($passengers[$r->id] ?? collect())->pluck('name')->all(), 'contact_phone' => $r->contact_phone,
                'purpose' => $r->purpose, 'remarks' => $r->remarks, 'reason' => $r->reason,
                'requested_by' => $users[$r->requested_by] ?? null, 'decided_by' => $users[$r->decided_by] ?? null,
                'trip_no' => $trip?->trip_no, 'trip_status' => $trip?->status, 'reg_no' => $trip?->reg_no, 'vehicle' => $trip?->vehicle,
                'driver' => $trip?->driver, 'driver_phone' => $trip?->driver_phone,
                // The driver's steps, for the requester's app (user, 2026-12-03).
                'accepted_at' => self::at($trip?->accepted_at), 'started_at' => self::at($trip?->started_at), 'ended_at' => self::at($trip?->ended_at),
                'created_at' => $r->created_at?->toIso8601String(),
            ];
        })->all();
    }
}
