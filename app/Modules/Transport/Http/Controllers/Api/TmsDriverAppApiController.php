<?php

declare(strict_types=1);

namespace App\Modules\Transport\Http\Controllers\Api;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Support\LicensedModules;
use App\Modules\QualityTally\Support\QtPins;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Transport\Models\TmsDriver;
use App\Modules\Transport\Models\TmsDuty;
use App\Modules\Transport\Models\TmsRequest;
use App\Modules\Transport\Models\TmsTrip;
use App\Modules\Transport\Support\TransportDriverApp;
use App\Modules\Transport\Support\TransportTime;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiException;
use App\Shared\Http\Api\ApiResponse;
use App\Shared\Http\Api\ErrorCode;
use App\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The drivers' app (AnnotechERP 39, step 4, part 1; plan §11):
 *  - sign in with the Company Code, the driver ID (a company driver's HR
 *    employee code, a rental driver's RD-0007) and the PIN Transport gave;
 *    one answer for a wrong company, ID or PIN, and five wrong PINs hold the
 *    ID for 15 minutes;
 *  - "Today": his vehicle (and, for a rental vehicle, whether the day has
 *    begun), and today's trips — the one under way first — each with whom to
 *    pick up where and when, where they go, and the phone to call;
 *  - his own PIN changed, and signing out.
 * Transport gives and takes the PIN on the Drivers screen (appPin, revoke).
 */
class TmsDriverAppApiController extends ApiController
{
    public function signIn(Request $request, IssueApiToken $tokens, TenantContext $context): JsonResponse
    {
        $d = $request->validate([
            'company_code' => ['required', 'string', 'max:50'],
            'driver_id' => ['required', 'string', 'max:50'],
            'pin' => ['required', 'digits:6'],
        ]);
        $code = Str::upper(trim($d['company_code']));
        $lock = 'tms-pin:'.sha1($code.'|'.Str::upper(trim($d['driver_id'])));
        if (RateLimiter::tooManyAttempts($lock, TransportDriverApp::TRIES)) {
            throw $this->locked($lock);
        }
        $company = Company::query()->whereRaw('upper(code) = ?', [$code])->first();
        $driver = $company ? TransportDriverApp::find($company, $d['driver_id']) : null;
        if (! TransportDriverApp::matches($driver, $d['pin'])) {
            RateLimiter::hit($lock, TransportDriverApp::LOCK_SECONDS);
            $left = RateLimiter::remaining($lock, TransportDriverApp::TRIES);
            if ($left <= 0) {
                throw $this->locked($lock);
            }
            throw new ApiException(ErrorCode::FORBIDDEN, __('transport.app.wrong', ['left' => $left]), meta: ['reason' => 'WRONG', 'left' => $left]);
        }
        if ($company->isSuspended()) {
            throw ApiException::of(ErrorCode::TENANT_SUSPENDED);
        }
        if (! LicensedModules::isEnabled($company->id, 'TRANSPORT')) {
            throw new ApiException(ErrorCode::FORBIDDEN, __('transport.app.module_off'), meta: ['reason' => 'MODULE_OFF']);
        }
        $user = $driver->user_id ? User::query()->find($driver->user_id) : null;
        if (! $driver->active || $user === null || ! $user->isActive() || ! $user->belongsToCompany($company->id)) {
            throw new ApiException(ErrorCode::FORBIDDEN, __('transport.app.inactive'), meta: ['reason' => 'INACTIVE']);
        }
        RateLimiter::clear($lock);

        $context->set($company->id, []);
        ['token' => $token, 'plain' => $plain] = $tokens->forUser($user, $company->id, 'Transport Driver App', ['transport.trip'], TransportDriverApp::TOKEN_DAYS);
        $token->forceFill(['tms_driver_id' => $driver->id])->save();

        return ApiResponse::ok(['access_token' => $plain, 'expires_at' => $token->expires_at?->toIso8601String()] + $this->profile($driver, $company));
    }

    /** Who he is (the app shows it at once and asks again in the background). */
    public function me(): JsonResponse
    {
        $driver = $this->driver();

        return ApiResponse::ok($this->profile($driver, Company::query()->findOrFail($driver->company_id)));
    }

    /** Today: his vehicle, the rental vehicle's day, and today's trips with the pickups. */
    public function today(): JsonResponse
    {
        $driver = $this->driver();
        $today = TransportTime::today();
        [$from, $to] = [CarbonImmutable::parse($today, TransportTime::TZ)->utc(), CarbonImmutable::parse($today, TransportTime::TZ)->addDay()->utc()];

        $vehicle = DB::table('tms_vehicles')->where('company_id', $driver->company_id)->where('driver_id', $driver->id)->where('status', '!=', 'DISPOSED')
            ->first(['id', 'reg_no', 'name', 'ownership', 'odometer_km', 'status', 'seats', 'fuel_type']);
        // The fuel form's price: the last paid for this fuel.
        $price = $vehicle?->fuel_type ? DB::table('tms_fuel_entries')->where('company_id', $driver->company_id)->where('fuel_type', $vehicle->fuel_type)->orderByDesc('filled_at')->value('unit_price') : null;
        $duty = $vehicle && $vehicle->ownership === 'RENTAL' ? TmsDuty::query()->where('vehicle_id', $vehicle->id)->whereDate('duty_date', $today)->first() : null;

        // The one under way first (whatever day it began), then today's in their order.
        $trips = TmsTrip::query()->where('driver_id', $driver->id)->where('status', '!=', 'CANCELLED')
            ->where(fn ($q) => $q->where('status', 'STARTED')->orWhere(fn ($w) => $w->where('planned_start_at', '>=', $from)->where('planned_start_at', '<', $to)))
            ->orderByRaw("case status when 'STARTED' then 0 when 'SCHEDULED' then 1 else 2 end")->orderBy('planned_start_at')->get();
        $rows = collect($this->tripRows($trips));
        $month = $this->monthSoFar($driver);

        return ApiResponse::ok([
            'date' => $today,
            'vehicle' => $vehicle ? (array) $vehicle + ['fuel_price' => $price] : null,
            'duty' => $duty ? ['id' => $duty->id, 'status' => $duty->status, 'start_km' => $duty->start_km, 'started_at' => TransportTime::field($duty->started_at), 'end_km' => $duty->end_km, 'ended_at' => TransportTime::field($duty->ended_at)] : null,
            'trips' => $rows->all(),
            'month' => $month,
            'counts' => ['total' => $rows->count(), 'done' => $rows->where('status', 'COMPLETED')->count(), 'running' => $rows->where('status', 'STARTED')->count(), 'left' => $rows->where('status', 'SCHEDULED')->count()],
        ]);
    }

    /** A fuel fill from his phone: his vehicle (or the one of his trip), the km, litres, price, pump and the receipt's photo. */
    public function fuel(Request $request, \App\Modules\Erp\Support\ResourceRegistry $registry): JsonResponse
    {
        $driver = $this->driver();
        $ref = $request->validate(['client_ref' => ['nullable', 'string', 'max:64']])['client_ref'] ?? null;
        if ($ref && ($same = \App\Modules\Transport\Models\TmsFuelEntry::query()->where('client_ref', $ref)->first())) {
            return ApiResponse::created($registry->find('transport-fuel')->present($same));
        }
        $request->merge(['vehicle_id' => $request->input('vehicle_id') ?: DB::table('tms_vehicles')->where('company_id', $driver->company_id)->where('driver_id', $driver->id)->value('id'), 'driver_id' => $driver->id]);
        $vehicle = (string) $request->input('vehicle_id');
        $his = DB::table('tms_vehicles')->where('id', $vehicle)->where('driver_id', $driver->id)->exists()
            || DB::table('tms_trips')->where('vehicle_id', $vehicle)->where('driver_id', $driver->id)->whereIn('status', ['SCHEDULED', 'STARTED'])->exists();
        if (! $his) {
            throw ValidationException::withMessages(['vehicle_id' => __('transport.app.v.not_his_vehicle')]);
        }
        $definition = $registry->find('transport-fuel');
        $data = $request->validate($definition->rules(null), $definition->messages());
        $row = DB::transaction(function () use ($definition, $data, $ref) {
            $row = new \App\Modules\Transport\Models\TmsFuelEntry;
            $row->fill($definition->beforeSave($data + $definition->defaults(), null) + ['client_ref' => $ref]);
            $row->save();
            $definition->afterSave($row, true);

            return $row;
        });

        return ApiResponse::created($definition->present($row->fresh()));
    }

    /**
     * His pay, month by month (plan §11.2 "Mine"; read only): each month's
     * night bill, holiday pay and OT as Transport worked it out, whether it is
     * approved and paid (a rental driver) or sent with the salary (a company
     * driver) — and this month so far, from his ended trips and days.
     */
    public function pay(): JsonResponse
    {
        $driver = $this->driver();
        $rows = \App\Modules\Transport\Models\TmsDriverPay::query()->where('driver_id', $driver->id)->orderByDesc('month')->limit(12)->get()
            ->map(fn ($p) => ['month' => $p->month, 'trips' => $p->trips, 'duties' => $p->duties, 'night_bill' => $p->night_bill, 'holiday_bill' => $p->holiday_bill,
                'ot_hours' => round($p->ot_minutes / 60, 2), 'ot_amount' => $p->ot_amount, 'total' => $p->total, 'status' => $p->status,
                'paid_on' => $p->paid_on?->format('Y-m-d'), 'payment_method' => $p->payment_method, 'payroll' => $p->payroll_sent_at !== null])->values()->all();
        $sofar = $this->monthSoFar($driver);

        return ApiResponse::ok(['driver_type' => $driver->driver_type, 'so_far' => $sofar, 'months' => $rows]);
    }

    /** His own photo and his licence's, taken in the app (Account): stored photos of this company. */
    public function updateProfile(Request $request): JsonResponse
    {
        $driver = $this->driver();
        $own = fn (string $a, mixed $v, \Closure $fail) => \App\Shared\Files\Models\FileAttachment::query()->whereKey($v)->where('company_id', $driver->company_id)->exists() ?: $fail(__('transport.trip.v.photo_required'));
        $d = $request->validate(['photo_id' => ['sometimes', 'nullable', 'string', $own], 'licence_photo_id' => ['sometimes', 'nullable', 'string', $own]]);
        $driver->forceFill($d)->save();

        return $this->me();
    }

    /** His photo or his licence's, for the app to show (only those two). */
    public function file(string $file): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $driver = $this->driver();
        abort_unless(in_array($file, array_filter([$driver->photo_id, $driver->licence_photo_id]), true), 404);
        $f = \App\Shared\Files\Models\FileAttachment::query()->where('company_id', $driver->company_id)->findOrFail($file);
        abort_unless(\Illuminate\Support\Facades\Storage::disk($f->disk)->exists($f->path), 404);

        return \Illuminate\Support\Facades\Storage::disk($f->disk)->response($f->path, $f->original_name, [
            'Content-Type' => $f->mime_type, 'Cache-Control' => 'private, max-age=86400', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * His trips beyond today (the Trips page): the last 14 days and the next 7,
     * newest first, each with its pickups and expenses as on Today.
     */
    public function trips(Request $request): JsonResponse
    {
        $driver = $this->driver();
        $today = CarbonImmutable::parse(TransportTime::today(), TransportTime::TZ);
        $rows = TmsTrip::query()->where('driver_id', $driver->id)->where('status', '!=', 'CANCELLED')
            ->where('planned_start_at', '>=', $today->subDays(14)->utc())->where('planned_start_at', '<', $today->addDays(8)->utc())
            ->orderByDesc('planned_start_at')->limit(200)->get();

        return ApiResponse::ok(['today' => $today->toDateString(), 'trips' => $this->tripRows($rows)]);
    }

    public function changePin(Request $request): JsonResponse
    {
        $driver = $this->driver();
        $d = $request->validate(['current_pin' => ['required', 'digits:6'], 'pin' => ['required', 'digits:6', 'confirmed']]);
        $lock = 'tms-pin-change:'.$driver->id;
        if (RateLimiter::tooManyAttempts($lock, TransportDriverApp::TRIES)) {
            throw $this->locked($lock);
        }
        if (! TransportDriverApp::matches($driver, $d['current_pin'])) {
            RateLimiter::hit($lock, TransportDriverApp::LOCK_SECONDS);
            throw ValidationException::withMessages(['current_pin' => __('transport.app.v.current_pin')]);
        }
        if (QtPins::weak($d['pin'])) {
            throw ValidationException::withMessages(['pin' => __('transport.app.v.weak_pin')]);
        }
        if ($d['pin'] === $d['current_pin']) {
            throw ValidationException::withMessages(['pin' => __('transport.app.v.same_pin')]);
        }
        RateLimiter::clear($lock);
        $driver->forceFill(['pin_hash' => Hash::make($d['pin']), 'pin_default' => false, 'pin_set_at' => now()])->save();
        // His other phones sign out; this one stays.
        PersonalAccessToken::query()->where('tms_driver_id', $driver->id)->whereKeyNot($this->caller()->token->id())->delete();

        return ApiResponse::ok(['pin_default' => false]);
    }

    public function signOut(): JsonResponse
    {
        $this->caller()->token->revoke();

        return ApiResponse::noContent();
    }

    /** Transport gives a driver the app with a PIN (or a new PIN): Drivers → App PIN. */
    public function appPin(Request $request, string $driver): JsonResponse
    {
        $this->allow('transport.manage');
        $row = TmsDriver::query()->findOrFail($driver);
        $d = $request->validate(['pin' => ['required', 'digits:6']]);
        if (! $row->active) {
            throw ValidationException::withMessages(['pin' => __('transport.app.v.driver_inactive')]);
        }
        if (! $row->driver_code) {
            throw ValidationException::withMessages(['pin' => __('transport.app.v.no_code')]);
        }
        TransportDriverApp::grant($row, $d['pin'], $this->caller()->auditUserId());

        return ApiResponse::ok(['driver_id' => $row->driver_code, 'company_code' => DB::table('companies')->where('id', $row->company_id)->value('code'), 'app' => true]);
    }

    public function revoke(string $driver): JsonResponse
    {
        $this->allow('transport.manage');
        TransportDriverApp::revoke(TmsDriver::query()->findOrFail($driver));

        return ApiResponse::ok(['app' => false]);
    }

    /**
     * Trips as the app shows them: time, number, state, where, the vehicle,
     * the pickups (whom, where, when, the phone) and the road expenses.
     *
     * @param  \Illuminate\Support\Collection<int, TmsTrip>  $trips
     * @return list<array<string, mixed>>
     */
    private function tripRows($trips): array
    {
        $vehicles = DB::table('tms_vehicles')->whereIn('id', $trips->pluck('vehicle_id'))->get(['id', 'reg_no', 'name', 'ownership'])->keyBy('id');
        $requests = TmsRequest::query()->whereIn('trip_id', $trips->pluck('id'))->whereNotIn('status', ['CANCELLED'])->orderBy('depart_at')->get()->groupBy('trip_id');
        $names = DB::table('tms_request_passengers')->whereIn('request_id', $requests->flatten()->pluck('id'))->orderBy('name')->get()->groupBy('request_id');
        $places = DB::table('tms_destinations')->whereIn('id', $requests->flatten()->pluck('from_destination_id')->merge($requests->flatten()->pluck('to_destination_id'))->filter())->pluck('name', 'id');
        $requesters = DB::table('users')->whereIn('id', $requests->flatten()->pluck('requested_by')->filter())->pluck('name', 'id');
        $expenses = DB::table('tms_trip_expenses')->whereIn('trip_id', $trips->pluck('id'))->orderBy('created_at')->get(['trip_id', 'kind', 'amount', 'note', 'receipt_photo_id'])->groupBy('trip_id');

        return $trips->map(function (TmsTrip $t) use ($vehicles, $requests, $names, $places, $requesters, $expenses): array {
            $v = $vehicles[$t->vehicle_id] ?? null;

            return [
                'trip_no' => $t->trip_no, 'status' => $t->status, 'destination' => $t->destination, 'passengers' => $t->passengers,
                'planned_start' => TransportTime::field($t->planned_start_at), 'accepted_at' => TransportTime::field($t->accepted_at), 'started_at' => TransportTime::field($t->started_at), 'ended_at' => TransportTime::field($t->ended_at),
                'vehicle_id' => $t->vehicle_id, 'reg_no' => $v?->reg_no, 'vehicle' => $v?->name, 'by_day' => $v?->ownership === 'RENTAL', 'start_km' => $t->start_km, 'end_km' => $t->end_km,
                'expenses' => ($expenses[$t->id] ?? collect())->map(fn ($e) => ['kind' => $e->kind, 'amount' => $e->amount, 'note' => $e->note, 'receipt' => (bool) $e->receipt_photo_id])->values()->all(),
                'pickups' => ($requests[$t->id] ?? collect())->map(fn (TmsRequest $r) => [
                    'request_no' => $r->request_no, 'status' => $r->status, 'at' => TransportTime::field($r->depart_at),
                    'pickup' => $r->from_destination_id ? ($places[$r->from_destination_id] ?? '') : (string) $r->from_place,
                    'to' => $r->to_destination_id ? ($places[$r->to_destination_id] ?? '') : (string) $r->to_place,
                    'names' => ($names[$r->id] ?? collect())->pluck('name')->all() ?: array_filter([$requesters[$r->requested_by] ?? null]),
                    'phone' => $r->contact_phone, 'passengers' => $r->passengers,
                ])->values()->all(),
            ];
        })->values()->all();

    }

    /** This month so far, from his ended trips and days. @return array<string, mixed> */
    private function monthSoFar(TmsDriver $driver): array
    {
        $month = CarbonImmutable::now(TransportTime::TZ)->startOfMonth();
        [$from, $to] = [$month->utc(), $month->addMonth()->utc()];
        $t = DB::table('tms_trips')->where('driver_id', $driver->id)->where('status', 'COMPLETED')->where('started_at', '>=', $from)->where('started_at', '<', $to)
            ->selectRaw('count(*) as n, coalesce(sum(night_bill),0) as night, coalesce(sum(holiday_bill),0) as holiday, coalesce(sum(ot_minutes),0) as ot_min, coalesce(sum(ot_amount),0) as ot')->first();
        $d = DB::table('tms_duties')->where('driver_id', $driver->id)->where('status', 'CLOSED')->whereDate('duty_date', '>=', $month->toDateString())->whereDate('duty_date', '<', $month->addMonth()->toDateString())
            ->selectRaw('count(*) as n, coalesce(sum(holiday_bill),0) as holiday, coalesce(sum(ot_minutes),0) as ot_min, coalesce(sum(ot_amount),0) as ot')->first();
        $out = ['month' => $month->format('Y-m'), 'trips' => (int) $t->n, 'duties' => (int) $d->n, 'night_bill' => round((float) $t->night, 2),
            'holiday_bill' => round((float) $t->holiday + (float) $d->holiday, 2), 'ot_hours' => round(((int) $t->ot_min + (int) $d->ot_min) / 60, 2), 'ot_amount' => round((float) $t->ot + (float) $d->ot, 2)];
        $out['total'] = round($out['night_bill'] + $out['holiday_bill'] + $out['ot_amount'], 2);

        return $out;
    }

    /** The driver this token signs in as: a driver's PIN token, or a login linked to a driver. */
    private function driver(): TmsDriver
    {
        $id = $this->caller()->token->transportDriverId();
        $driver = $id ? TmsDriver::query()->find($id) : TmsDriver::query()->where('user_id', $this->caller()->user?->id)->first();
        if ($driver === null) {
            throw ApiException::of(ErrorCode::FORBIDDEN, __('transport.app.not_driver'));
        }

        return $driver;
    }

    /** @return array<string, mixed> */
    private function profile(TmsDriver $driver, Company $company): array
    {
        return [
            'driver' => ['id' => $driver->id, 'code' => $driver->driver_code, 'name' => $driver->name, 'type' => $driver->driver_type, 'phone' => $driver->phone,
                'vendor' => $driver->vendor_id ? DB::table('tms_vendors')->where('id', $driver->vendor_id)->value('name') : null,
                'licence_expiry' => $driver->licence_expiry?->format('Y-m-d'), 'licence_no' => $driver->licence_no, 'licence_class' => $driver->licence_class,
                'licence_days_left' => $driver->licence_expiry ? (int) CarbonImmutable::now(TransportTime::TZ)->startOfDay()->diffInDays(CarbonImmutable::parse($driver->licence_expiry->format('Y-m-d'), TransportTime::TZ), false) : null,
                'photo_id' => $driver->photo_id, 'licence_photo_id' => $driver->licence_photo_id,
                'vehicle' => DB::table('tms_vehicles')->where('driver_id', $driver->id)->where('status', '!=', 'DISPOSED')->value('reg_no')],
            'company' => ['id' => $company->id, 'code' => $company->code, 'name' => $company->name],
            'pin_default' => (bool) $driver->pin_default,
        ];
    }

    private function locked(string $lock): ApiException
    {
        $minutes = (int) ceil(RateLimiter::availableIn($lock) / 60);

        return new ApiException(ErrorCode::FORBIDDEN, __('transport.app.locked', ['minutes' => max(1, $minutes)]), meta: ['reason' => 'LOCKED', 'minutes' => $minutes]);
    }
}
