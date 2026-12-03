<?php

declare(strict_types=1);

namespace App\Modules\Transport\Http\Controllers\Api;

use App\Modules\Transport\Models\TmsFine;
use App\Modules\Transport\Models\TmsRentalBill;
use App\Modules\Transport\Models\TmsRentalContract;
use App\Modules\Transport\Support\TransportTime;
use App\Modules\Transport\Support\TransportLedger;
use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rental Bills (AnnotechERP 39, step 3; user 2026-12-02: the billing type is
 * the contract's). For a month, every contract running in it gets a bill
 * worked out from the vehicle's closed daily duties and its trips:
 *  - by km: the km × the rate; by day: the days on duty × the rate;
 *  - by trip: the trips × the rate; monthly: the fixed amount, plus the km
 *    over the included km × the extra-km rate;
 * less the vehicle's unpaid fines its vendor pays. The vendor's own bill no
 * and amount are entered to compare. A draft is worked out again on request;
 * approved, it stands; paid, it is closed. The rental drivers' night bill and
 * OT are not in it — they are paid to the drivers (Driver Pay).
 * Numbered RB-2612-0001.
 */
class TmsRentalBillApiController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $this->allowEither('transport.manage', 'transport.view', 'transport.approve');
        $month = $this->month($request);

        return ApiResponse::ok(['month' => $month, 'rows' => $this->present(TmsRentalBill::query()->where('month', $month)->orderBy('bill_no')->get())]);
    }

    /** Work out the month's bills: a new one per running contract, a draft again; approved and paid ones stand. */
    public function generate(Request $request): JsonResponse
    {
        $this->allow('transport.manage');
        $month = $this->month($request);
        [$from, $to] = $this->span($month);
        $contracts = TmsRentalContract::query()->where('active', true)->whereDate('start_date', '<', $to->toDateString())
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $from->toDateString()))->get();
        $made = 0;
        DB::transaction(function () use ($contracts, $month, $from, $to, &$made): void {
            foreach ($contracts as $contract) {
                $bill = TmsRentalBill::query()->where('contract_id', $contract->id)->where('month', $month)->first();
                if ($bill && $bill->status !== 'DRAFT') {
                    continue;
                }
                $values = $this->work($contract, $from, $to);
                if ($bill) {
                    $bill->update($values);
                } else {
                    $bill = TmsRentalBill::query()->create($values + ['bill_no' => TransportTime::next(TmsRentalBill::class, 'bill_no', 'RB'), 'contract_id' => $contract->id,
                        'vendor_id' => $contract->vendor_id, 'vehicle_id' => $contract->vehicle_id, 'month' => $month, 'billing_type' => $contract->billing_type, 'status' => 'DRAFT']);
                }
                // The vendor's fines taken off this bill.
                TmsFine::query()->where('rental_bill_id', $bill->id)->update(['rental_bill_id' => null]);
                $this->vendorFines($contract, $from, $to)->each(fn (TmsFine $f) => $f->update(['rental_bill_id' => $bill->id]));
                $made++;
            }
        });

        return ApiResponse::ok(['made' => $made, 'month' => $month, 'rows' => $this->present(TmsRentalBill::query()->where('month', $month)->orderBy('bill_no')->get())]);
    }

    public function update(Request $request, string $bill): JsonResponse
    {
        $this->allow('transport.manage');
        $row = $this->find($bill);
        $d = $request->validate(['vendor_bill_no' => ['nullable', 'string', 'max:64'], 'vendor_amount' => ['nullable', 'numeric', 'min:0'], 'remarks' => ['nullable', 'string', 'max:2000']]);
        if ($row->status === 'PAID') {
            throw ValidationException::withMessages(['status' => __('transport.bill2.v.paid')]);
        }
        $row->update($d);

        return ApiResponse::ok($this->present(collect([$row->fresh()]))[0]);
    }

    public function approve(string $bill): JsonResponse
    {
        $this->allow('transport.approve');
        $row = $this->find($bill);
        if ($row->status !== 'DRAFT') {
            throw ValidationException::withMessages(['status' => __('transport.bill2.v.not_draft')]);
        }
        $row->update(['status' => 'APPROVED', 'approved_by' => $this->caller()->auditUserId(), 'approved_at' => now()]);
        TransportLedger::rentalBill($row);

        return ApiResponse::ok($this->present(collect([$row->fresh()]))[0]);
    }

    public function pay(Request $request, string $bill): JsonResponse
    {
        $this->allow('transport.approve');
        $row = $this->find($bill);
        $paid = $request->validate(['paid_on' => ['nullable', 'date']])['paid_on'] ?? TransportTime::today();
        if ($row->status !== 'APPROVED') {
            throw ValidationException::withMessages(['status' => __('transport.bill2.v.not_approved')]);
        }
        DB::transaction(function () use ($row, $paid): void {
            $row->update(['status' => 'PAID', 'paid_on' => $paid]);
            // The vendor's fines settled through this bill.
            TmsFine::query()->where('rental_bill_id', $row->id)->where('status', 'UNPAID')->update(['status' => 'PAID', 'paid_on' => $paid]);
        });

        return ApiResponse::ok($this->present(collect([$row->fresh()]))[0]);
    }

    /** @return array<string, mixed> */
    private function work(TmsRentalContract $c, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $duties = $c->vehicle_id ? DB::table('tms_duties')->where('vehicle_id', $c->vehicle_id)->where('status', 'CLOSED')
            ->whereDate('duty_date', '>=', $from->toDateString())->whereDate('duty_date', '<', $to->toDateString())->get(['start_km', 'end_km']) : collect();
        $trips = $c->vehicle_id ? DB::table('tms_trips')->where('vehicle_id', $c->vehicle_id)->where('status', 'COMPLETED')
            ->where('planned_start_at', '>=', CarbonImmutable::parse($from->toDateString(), TransportTime::TZ)->utc())
            ->where('planned_start_at', '<', CarbonImmutable::parse($to->toDateString(), TransportTime::TZ)->utc())->count() : 0;
        $days = $duties->count();
        $km = (int) $duties->sum(fn ($d) => max(0, (int) $d->end_km - (int) $d->start_km));
        $rate = (float) $c->rate;
        $base = match ($c->billing_type) {
            'KM' => $km * $rate,
            'DAY' => $days * $rate,
            'TRIP' => $trips * $rate,
            default => (float) $c->monthly_amount,
        };
        $extraKm = $c->billing_type === 'MONTHLY' && $c->km_limit ? max(0, $km - (int) $c->km_limit) : 0;
        $extra = $extraKm * (float) $c->extra_km_rate;
        $fines = (float) $this->vendorFines($c, $from, $to)->sum('amount');

        return ['days' => $days, 'km' => $km, 'trips' => $trips, 'base_amount' => round($base, 2), 'extra_km' => $extraKm, 'extra_amount' => round($extra, 2),
            'fines' => round($fines, 2), 'total' => round($base + $extra - $fines, 2)];
    }

    /** @return \Illuminate\Support\Collection<int, TmsFine> the vehicle's unpaid fines of the month that its vendor pays */
    private function vendorFines(TmsRentalContract $c, CarbonImmutable $from, CarbonImmutable $to)
    {
        if (! $c->vehicle_id) {
            return collect();
        }

        return TmsFine::query()->where('vehicle_id', $c->vehicle_id)->where('payer', 'VENDOR')->where('status', 'UNPAID')
            ->whereDate('case_date', '>=', $from->toDateString())->whereDate('case_date', '<', $to->toDateString())->get();
    }

    private function month(Request $request): string
    {
        return $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? CarbonImmutable::now(TransportTime::TZ)->format('Y-m');
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} the month's first day and the next month's */
    private function span(string $month): array
    {
        $from = CarbonImmutable::parse($month.'-01');

        return [$from, $from->addMonth()];
    }

    private function find(string $no): TmsRentalBill
    {
        $row = TmsRentalBill::query()->where('bill_no', $no)->first();
        abort_if($row === null, 404);

        return $row;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, TmsRentalBill>  $rows
     * @return list<array<string, mixed>>
     */
    private function present($rows): array
    {
        $vendors = DB::table('tms_vendors')->whereIn('id', $rows->pluck('vendor_id'))->pluck('name', 'id');
        $vehicles = DB::table('tms_vehicles')->whereIn('id', $rows->pluck('vehicle_id')->filter())->pluck('reg_no', 'id');
        $contracts = DB::table('tms_rental_contracts')->whereIn('id', $rows->pluck('contract_id'))->get(['id', 'contract_no', 'rate', 'monthly_amount', 'km_limit', 'extra_km_rate'])->keyBy('id');

        return $rows->map(fn (TmsRentalBill $b) => [
            'id' => $b->id, 'bill_no' => $b->bill_no, 'month' => $b->month, 'status' => $b->status, 'billing_type' => $b->billing_type,
            'vendor' => $vendors[$b->vendor_id] ?? null, 'reg_no' => $b->vehicle_id ? ($vehicles[$b->vehicle_id] ?? null) : null,
            'contract_no' => $contracts[$b->contract_id]->contract_no ?? null, 'rate' => $contracts[$b->contract_id]->rate ?? null,
            'monthly_amount' => $contracts[$b->contract_id]->monthly_amount ?? null, 'km_limit' => $contracts[$b->contract_id]->km_limit ?? null,
            'days' => $b->days, 'km' => $b->km, 'trips' => $b->trips, 'base_amount' => $b->base_amount, 'extra_km' => $b->extra_km, 'extra_amount' => $b->extra_amount,
            'fines' => $b->fines, 'total' => $b->total, 'vendor_bill_no' => $b->vendor_bill_no, 'vendor_amount' => $b->vendor_amount,
            'difference' => $b->vendor_amount !== null ? round((float) $b->vendor_amount - (float) $b->total, 2) : null,
            'approved_at' => TransportTime::field($b->approved_at), 'paid_on' => $b->paid_on?->format('Y-m-d'), 'remarks' => $b->remarks,
        ])->all();
    }
}
