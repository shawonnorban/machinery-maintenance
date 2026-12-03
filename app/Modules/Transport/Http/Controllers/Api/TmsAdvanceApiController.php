<?php

declare(strict_types=1);

namespace App\Modules\Transport\Http\Controllers\Api;

use App\Modules\Transport\Models\TmsAdvance;
use App\Modules\Transport\Models\TmsAdvanceLine;
use App\Modules\Transport\Support\TransportTime;
use App\Modules\Transport\Support\TransportLedger;
use App\Shared\Files\Models\FileAttachment;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use App\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Driver Cash Advances (AnnotechERP 39, plan §9 #5). Cash given to a driver
 * for the road (ADV-2612-0001) is accounted for before it is closed:
 *  - the fuel fills and trip expenses he paid from it are ticked onto it —
 *    they stay on their own records, so a cost never counts twice;
 *  - other spending (food on a long trip, a repair on the road, a wash …) is
 *    written on the advance as a line with its receipt;
 *  - settling (`transport.approve`) fixes what was spent: what is left he
 *    gives back, what he spent over it is paid to him.
 * Giving a driver a new advance while one is open asks to be confirmed.
 */
class TmsAdvanceApiController extends ApiController
{
    public const LINE_KINDS = ['FOOD', 'REPAIR', 'WASH', 'OTHER'];

    /** An advance open longer than this is flagged. */
    public const DUE_DAYS = 7;

    public function index(Request $request): JsonResponse
    {
        $this->allowEither('transport.manage', 'transport.view', 'transport.approve');
        $f = $request->validate(['status' => ['nullable', Rule::in(['OPEN', 'SETTLED'])]]);
        $rows = TmsAdvance::query()->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByRaw("case status when 'OPEN' then 0 else 1 end")->orderByDesc('given_on')->orderByDesc('advance_no')->limit(1000)->get();

        return ApiResponse::ok($this->present($rows));
    }

    public function show(string $advance): JsonResponse
    {
        $this->allowEither('transport.manage', 'transport.view', 'transport.approve');
        $row = $this->find($advance);
        $out = $this->present(collect([$row]))[0];
        $out['fuel'] = $this->fuel($row, linked: true);
        $out['expenses'] = $this->expenses($row, linked: true);
        $out['lines'] = TmsAdvanceLine::query()->where('advance_id', $row->id)->orderBy('spent_on')->get(['id', 'spent_on', 'kind', 'amount', 'note', 'receipt_photo_id'])
            ->map(fn ($l) => ['id' => $l->id, 'spent_on' => $l->spent_on?->format('Y-m-d'), 'kind' => $l->kind, 'amount' => $l->amount, 'note' => $l->note, 'receipt_photo_id' => $l->receipt_photo_id])->all();
        if ($row->status === 'OPEN') {
            // What he may have paid from it: his fills and his trips' expenses since it was given, on no advance yet.
            $out['candidates'] = ['fuel' => $this->fuel($row, linked: false), 'expenses' => $this->expenses($row, linked: false)];
        }

        return ApiResponse::ok($out);
    }

    public function store(Request $request): JsonResponse
    {
        $this->allow('transport.manage');
        $company = app(TenantContext::class)->companyId();
        $d = $request->validate([
            'driver_id' => ['required', Rule::exists('tms_drivers', 'id')->where('company_id', $company)],
            'vehicle_id' => ['nullable', Rule::exists('tms_vehicles', 'id')->where('company_id', $company)],
            'given_on' => ['nullable', 'date', 'before_or_equal:today'],
            'amount' => ['required', 'numeric', 'min:1', 'max:9999999'],
            'purpose' => ['nullable', 'string', 'max:255'],
            'payment_method' => ['required', Rule::in(TmsDriverPayApiController::METHODS)],
            'payment_ref' => ['nullable', 'string', 'max:64'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'confirm' => ['nullable', 'boolean'],
        ]);
        $open = TmsAdvance::query()->where('driver_id', $d['driver_id'])->where('status', 'OPEN')->orderBy('given_on')->get();
        if ($open->isNotEmpty() && empty($d['confirm'])) {
            $first = $this->present($open)[0];
            throw ValidationException::withMessages(['confirm' => __('transport.adv.v.open_exists', ['no' => $first['advance_no'], 'balance' => number_format((float) $first['balance'], 2)])]);
        }
        $vehicle = $d['vehicle_id'] ?? DB::table('tms_vehicles')->where('driver_id', $d['driver_id'])->value('id');
        $row = TmsAdvance::query()->create([
            'advance_no' => TransportTime::next(TmsAdvance::class, 'advance_no', 'ADV'), 'driver_id' => $d['driver_id'], 'vehicle_id' => $vehicle,
            'given_on' => $d['given_on'] ?? TransportTime::today(), 'amount' => $d['amount'], 'purpose' => $d['purpose'] ?? null,
            'payment_method' => $d['payment_method'], 'payment_ref' => $d['payment_ref'] ?? null, 'remarks' => $d['remarks'] ?? null,
            'status' => 'OPEN', 'given_by' => $this->caller()->auditUserId(),
        ]);

        return ApiResponse::created($this->present(collect([$row]))[0]);
    }

    /** The fills and trip expenses paid from the advance: the lists sent replace what was ticked. */
    public function items(Request $request, string $advance): JsonResponse
    {
        $this->allow('transport.manage');
        $row = $this->open($advance);
        $d = $request->validate(['fuel_ids' => ['present', 'array'], 'fuel_ids.*' => ['string'], 'expense_ids' => ['present', 'array'], 'expense_ids.*' => ['string']]);
        $fuelOk = collect($this->fuel($row, linked: false))->pluck('id')->merge(collect($this->fuel($row, linked: true))->pluck('id'));
        $expOk = collect($this->expenses($row, linked: false))->pluck('id')->merge(collect($this->expenses($row, linked: true))->pluck('id'));
        $fuel = array_values(array_intersect($d['fuel_ids'], $fuelOk->all()));
        $exp = array_values(array_intersect($d['expense_ids'], $expOk->all()));
        DB::transaction(function () use ($row, $fuel, $exp): void {
            DB::table('tms_fuel_entries')->where('advance_id', $row->id)->whereNotIn('id', $fuel)->update(['advance_id' => null]);
            DB::table('tms_fuel_entries')->whereIn('id', $fuel)->update(['advance_id' => $row->id]);
            DB::table('tms_trip_expenses')->where('advance_id', $row->id)->whereNotIn('id', $exp)->update(['advance_id' => null]);
            DB::table('tms_trip_expenses')->whereIn('id', $exp)->update(['advance_id' => $row->id]);
        });

        return $this->show($row->advance_no);
    }

    public function addLine(Request $request, string $advance): JsonResponse
    {
        $this->allow('transport.manage');
        $row = $this->open($advance);
        $company = app(TenantContext::class)->companyId();
        $d = $request->validate([
            'spent_on' => ['nullable', 'date', 'before_or_equal:today'],
            'kind' => ['required', Rule::in(self::LINE_KINDS)],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999'],
            'note' => ['nullable', 'string', 'max:255'],
            'receipt_photo_id' => ['nullable', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($company): void {
                if (! FileAttachment::query()->whereKey($value)->where('attachable_type', TmsPhotoApiController::TYPE)->where('company_id', $company)->exists()) {
                    $fail(__('transport.trip.v.photo_required'));
                }
            }],
        ]);
        $on = $d['spent_on'] ?? TransportTime::today();
        if ($on < $row->given_on->format('Y-m-d')) {
            throw ValidationException::withMessages(['spent_on' => __('transport.adv.v.before_given')]);
        }
        TmsAdvanceLine::query()->create(['advance_id' => $row->id, 'spent_on' => $on, 'kind' => $d['kind'], 'amount' => $d['amount'], 'note' => $d['note'] ?? null, 'receipt_photo_id' => $d['receipt_photo_id'] ?? null]);

        return $this->show($row->advance_no);
    }

    public function removeLine(string $advance, string $line): JsonResponse
    {
        $this->allow('transport.manage');
        $row = $this->open($advance);
        TmsAdvanceLine::query()->where('advance_id', $row->id)->whereKey($line)->delete();

        return $this->show($row->advance_no);
    }

    public function settle(Request $request, string $advance): JsonResponse
    {
        $this->allow('transport.approve');
        $row = $this->open($advance);
        $d = $request->validate(['settled_on' => ['nullable', 'date', 'before_or_equal:today'], 'note' => ['nullable', 'string', 'max:2000']]);
        $spent = $this->spent($row);
        $row->update([
            'status' => 'SETTLED', 'spent' => $spent, 'balance' => round((float) $row->amount - $spent, 2), 'settled_on' => $d['settled_on'] ?? TransportTime::today(),
            'settled_by' => $this->caller()->auditUserId(), 'settle_note' => $d['note'] ?? null,
        ]);
        TransportLedger::advance($row);

        return $this->show($row->advance_no);
    }

    /** What the advance paid: its ticked fills and trip expenses and its own lines. */
    private function spent(TmsAdvance $row): float
    {
        return round((float) DB::table('tms_fuel_entries')->where('advance_id', $row->id)->sum('amount')
            + (float) DB::table('tms_trip_expenses')->where('advance_id', $row->id)->sum('amount')
            + (float) DB::table('tms_advance_lines')->where('advance_id', $row->id)->sum('amount'), 2);
    }

    /** @return list<array<string, mixed>> the driver's fills on this advance, or (not linked) since it was given and on none */
    private function fuel(TmsAdvance $row, bool $linked): array
    {
        $from = CarbonImmutable::parse($row->given_on->format('Y-m-d'), TransportTime::TZ)->utc();

        return DB::table('tms_fuel_entries as f')->leftJoin('tms_vehicles as v', 'v.id', '=', 'f.vehicle_id')
            ->when($linked, fn ($q) => $q->where('f.advance_id', $row->id), fn ($q) => $q->whereNull('f.advance_id')->where('f.driver_id', $row->driver_id)->where('f.filled_at', '>=', $from))
            ->orderBy('f.filled_at')->limit(300)->get(['f.id', 'f.filled_at', 'v.reg_no', 'f.litres', 'f.amount', 'f.station'])
            ->map(fn ($f) => ['id' => $f->id, 'at' => TransportTime::field(CarbonImmutable::parse($f->filled_at, 'UTC')), 'reg_no' => $f->reg_no, 'litres' => $f->litres, 'amount' => $f->amount, 'station' => $f->station])->all();
    }

    /** @return list<array<string, mixed>> the expenses of his trips on this advance, or (not linked) since it was given and on none */
    private function expenses(TmsAdvance $row, bool $linked): array
    {
        $from = CarbonImmutable::parse($row->given_on->format('Y-m-d'), TransportTime::TZ)->utc();

        return DB::table('tms_trip_expenses as e')->join('tms_trips as t', 't.id', '=', 'e.trip_id')
            ->when($linked, fn ($q) => $q->where('e.advance_id', $row->id), fn ($q) => $q->whereNull('e.advance_id')->where('t.driver_id', $row->driver_id)->where('t.started_at', '>=', $from))
            ->orderBy('t.started_at')->limit(300)->get(['e.id', 'e.kind', 'e.amount', 'e.note', 't.trip_no', 't.started_at'])
            ->map(fn ($e) => ['id' => $e->id, 'trip_no' => $e->trip_no, 'at' => $e->started_at ? TransportTime::field(CarbonImmutable::parse($e->started_at, 'UTC')) : null, 'kind' => $e->kind, 'amount' => $e->amount, 'note' => $e->note])->all();
    }

    private function find(string $no): TmsAdvance
    {
        $row = TmsAdvance::query()->where('advance_no', $no)->first();
        abort_if($row === null, 404);

        return $row;
    }

    private function open(string $no): TmsAdvance
    {
        $row = $this->find($no);
        if ($row->status !== 'OPEN') {
            throw ValidationException::withMessages(['status' => __('transport.adv.v.settled')]);
        }

        return $row;
    }

    /**
     * @param  Collection<int, TmsAdvance>  $rows
     * @return list<array<string, mixed>>
     */
    private function present(Collection $rows): array
    {
        $drivers = DB::table('tms_drivers')->whereIn('id', $rows->pluck('driver_id'))->get(['id', 'name', 'driver_type', 'phone'])->keyBy('id');
        $vehicles = DB::table('tms_vehicles')->whereIn('id', $rows->pluck('vehicle_id')->filter())->pluck('reg_no', 'id');
        $open = $rows->where('status', 'OPEN')->pluck('id');
        $sum = fn (string $table) => DB::table($table)->whereIn('advance_id', $open)->groupBy('advance_id')->selectRaw('advance_id, sum(amount) as s')->pluck('s', 'advance_id');
        [$fuel, $exp, $lines] = [$sum('tms_fuel_entries'), $sum('tms_trip_expenses'), $sum('tms_advance_lines')];
        $today = CarbonImmutable::now(TransportTime::TZ)->startOfDay();

        return $rows->map(function (TmsAdvance $a) use ($drivers, $vehicles, $fuel, $exp, $lines, $today): array {
            $d = $drivers[$a->driver_id] ?? null;
            $spent = $a->status === 'OPEN' ? round((float) ($fuel[$a->id] ?? 0) + (float) ($exp[$a->id] ?? 0) + (float) ($lines[$a->id] ?? 0), 2) : (float) $a->spent;
            $days = $a->status === 'OPEN' ? (int) CarbonImmutable::parse($a->given_on->format('Y-m-d'), TransportTime::TZ)->diffInDays($today) : null;

            return [
                'id' => $a->id, 'advance_no' => $a->advance_no, 'status' => $a->status, 'driver_id' => $a->driver_id, 'driver' => $d?->name, 'driver_type' => $d?->driver_type, 'phone' => $d?->phone,
                'reg_no' => $a->vehicle_id ? ($vehicles[$a->vehicle_id] ?? null) : null, 'given_on' => $a->given_on?->format('Y-m-d'), 'amount' => $a->amount, 'purpose' => $a->purpose,
                'payment_method' => $a->payment_method, 'payment_ref' => $a->payment_ref, 'spent' => number_format($spent, 2, '.', ''),
                'balance' => number_format((float) $a->amount - $spent, 2, '.', ''), 'days_open' => $days, 'overdue' => $days !== null && $days > self::DUE_DAYS,
                'settled_on' => $a->settled_on?->format('Y-m-d'), 'settle_note' => $a->settle_note, 'remarks' => $a->remarks,
            ];
        })->values()->all();
    }
}
