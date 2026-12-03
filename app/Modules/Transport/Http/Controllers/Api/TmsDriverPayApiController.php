<?php

declare(strict_types=1);

namespace App\Modules\Transport\Http\Controllers\Api;

use App\Modules\Transport\Models\TmsDriverPay;
use App\Modules\Transport\Support\TransportTime;
use App\Modules\Transport\Support\TransportLedger;
use App\Modules\Transport\Support\TransportPayroll;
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
 * Driver Pay (AnnotechERP 39, step 3; plan §10.6). For a month, each driver's
 * pay is added up from what his ended trips (office vehicles) and closed
 * daily duties (rental vehicles) earned — night bill, holiday pay, OT — and
 * approved. A rental driver is then paid directly, apart from the vendor's
 * bill (user, 2026-12-02): the day, the way (cash, bKash, Nagad, bank) and a
 * reference are kept. A company driver's goes to HR Payroll in step 5.
 * A draft is worked out again on request; approved and paid ones stand.
 */
class TmsDriverPayApiController extends ApiController
{
    public const METHODS = ['CASH', 'BKASH', 'NAGAD', 'BANK'];

    public function index(Request $request): JsonResponse
    {
        $this->allowEither('transport.manage', 'transport.view', 'transport.approve');
        $month = $this->month($request);

        return ApiResponse::ok(['month' => $month, 'rows' => $this->present(TmsDriverPay::query()->where('month', $month)->get())]);
    }

    public function generate(Request $request): JsonResponse
    {
        $this->allow('transport.manage');
        $month = $this->month($request);
        $from = CarbonImmutable::parse($month.'-01', TransportTime::TZ);
        $fromUtc = $from->utc();
        $toUtc = $from->addMonth()->utc();
        $company = app(TenantContext::class)->companyId();
        $trips = DB::table('tms_trips')->where('company_id', $company)->where('status', 'COMPLETED')->where('started_at', '>=', $fromUtc)->where('started_at', '<', $toUtc)
            ->groupBy('driver_id')->selectRaw('driver_id, count(*) as n, sum(night_bill) as night, sum(holiday_bill) as holiday, sum(ot_minutes) as ot_min, sum(ot_amount) as ot')->get()->keyBy('driver_id');
        $duties = DB::table('tms_duties')->where('company_id', $company)->where('status', 'CLOSED')->whereDate('duty_date', '>=', $from->toDateString())->whereDate('duty_date', '<', $from->addMonth()->toDateString())
            ->groupBy('driver_id')->selectRaw('driver_id, count(*) as n, sum(holiday_bill) as holiday, sum(ot_minutes) as ot_min, sum(ot_amount) as ot')->get()->keyBy('driver_id');
        $made = 0;
        DB::transaction(function () use ($trips, $duties, $month, &$made): void {
            foreach ($trips->keys()->merge($duties->keys())->unique() as $driverId) {
                $row = TmsDriverPay::query()->where('driver_id', $driverId)->where('month', $month)->first();
                if ($row && $row->status !== 'DRAFT') {
                    continue;
                }
                $t = $trips[$driverId] ?? null;
                $d = $duties[$driverId] ?? null;
                $night = (float) ($t->night ?? 0);
                $holiday = (float) ($t->holiday ?? 0) + (float) ($d->holiday ?? 0);
                $ot = (float) ($t->ot ?? 0) + (float) ($d->ot ?? 0);
                $values = ['trips' => (int) ($t->n ?? 0), 'duties' => (int) ($d->n ?? 0), 'night_bill' => round($night, 2), 'holiday_bill' => round($holiday, 2),
                    'ot_minutes' => (int) ($t->ot_min ?? 0) + (int) ($d->ot_min ?? 0), 'ot_amount' => round($ot, 2), 'total' => round($night + $holiday + $ot, 2)];
                $row ? $row->update($values) : TmsDriverPay::query()->create($values + ['driver_id' => $driverId, 'month' => $month, 'status' => 'DRAFT']);
                $made++;
            }
        });

        return ApiResponse::ok(['made' => $made, 'month' => $month, 'rows' => $this->present(TmsDriverPay::query()->where('month', $month)->get())]);
    }

    public function approve(string $pay): JsonResponse
    {
        $this->allow('transport.approve');
        $row = $this->find($pay);
        if ($row->status !== 'DRAFT') {
            throw ValidationException::withMessages(['status' => __('transport.bill2.v.not_draft')]);
        }
        $row->update(['status' => 'APPROVED', 'approved_by' => $this->caller()->auditUserId(), 'approved_at' => now()]);
        TransportLedger::driverPay($row);

        return ApiResponse::ok($this->present(collect([$row->fresh()]))[0]);
    }

    public function pay(Request $request, string $pay): JsonResponse
    {
        $this->allow('transport.approve');
        $row = $this->find($pay);
        $d = $request->validate(['paid_on' => ['nullable', 'date'], 'payment_method' => ['required', Rule::in(self::METHODS)], 'payment_ref' => ['nullable', 'string', 'max:64']]);
        if ($row->status !== 'APPROVED') {
            throw ValidationException::withMessages(['status' => __('transport.bill2.v.not_approved')]);
        }
        $row->update(['status' => 'PAID', 'paid_on' => $d['paid_on'] ?? TransportTime::today(), 'payment_method' => $d['payment_method'], 'payment_ref' => $d['payment_ref'] ?? null]);

        return ApiResponse::ok($this->present(collect([$row->fresh()]))[0]);
    }

    /** A month's company drivers' pay, and the fines they pay, to HR Payroll (TransportPayroll). */
    public function payroll(Request $request): JsonResponse
    {
        $this->allow('transport.approve');
        $month = $this->month($request);
        $sent = TransportPayroll::send(app(TenantContext::class)->companyId(), $month);

        return ApiResponse::ok(['sent' => $sent, 'month' => $month, 'rows' => $this->present(TmsDriverPay::query()->where('month', $month)->get())]);
    }

    private function month(Request $request): string
    {
        return $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? CarbonImmutable::now(TransportTime::TZ)->format('Y-m');
    }

    private function find(string $id): TmsDriverPay
    {
        $row = TmsDriverPay::query()->find($id);
        abort_if($row === null, 404);

        return $row;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, TmsDriverPay>  $rows
     * @return list<array<string, mixed>>
     */
    private function present($rows): array
    {
        $drivers = DB::table('tms_drivers')->whereIn('id', $rows->pluck('driver_id'))->get(['id', 'name', 'driver_code', 'driver_type', 'phone', 'vendor_id'])->keyBy('id');
        $vendors = DB::table('tms_vendors')->whereIn('id', $drivers->pluck('vendor_id')->filter())->pluck('name', 'id');

        return $rows->map(function (TmsDriverPay $p) use ($drivers, $vendors): array {
            $d = $drivers[$p->driver_id] ?? null;

            return [
                'id' => $p->id, 'month' => $p->month, 'status' => $p->status, 'driver' => $d?->name, 'driver_code' => $d?->driver_code, 'driver_type' => $d?->driver_type,
                'phone' => $d?->phone, 'vendor' => $d?->vendor_id ? ($vendors[$d->vendor_id] ?? null) : null,
                'trips' => $p->trips, 'duties' => $p->duties, 'night_bill' => $p->night_bill, 'holiday_bill' => $p->holiday_bill,
                'ot_hours' => round($p->ot_minutes / 60, 2), 'ot_amount' => $p->ot_amount, 'total' => $p->total,
                'approved_at' => TransportTime::field($p->approved_at), 'paid_on' => $p->paid_on?->format('Y-m-d'), 'payment_method' => $p->payment_method, 'payment_ref' => $p->payment_ref,
                'payroll_sent_at' => TransportTime::field($p->payroll_sent_at),
            ];
        })->sortBy([['driver_type', 'asc'], ['driver', 'asc']])->values()->all();
    }
}
