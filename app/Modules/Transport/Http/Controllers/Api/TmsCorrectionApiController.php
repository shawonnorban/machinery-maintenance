<?php

declare(strict_types=1);

namespace App\Modules\Transport\Http\Controllers\Api;

use App\Modules\Transport\Models\TmsAdvance;
use App\Modules\Transport\Models\TmsDriverPay;
use App\Modules\Transport\Models\TmsDuty;
use App\Modules\Transport\Models\TmsFine;
use App\Modules\Transport\Models\TmsMaintenanceBill;
use App\Modules\Transport\Models\TmsMaintenanceBillLine;
use App\Modules\Transport\Models\TmsRentalBill;
use App\Modules\Transport\Models\TmsTrip;
use App\Modules\Transport\Support\TmsMeter;
use App\Modules\Transport\Support\TransportCorrections;
use App\Modules\Transport\Support\TransportLedger;
use App\Modules\Transport\Support\TransportTime;
use App\Modules\Transport\Support\TripPay;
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
 * Correcting a wrong entry in Transport (user, 2026-12-03). The rule, one for
 * every record:
 *
 *  - while it is still Transport's (a bill not posted, a month's pay or rental
 *    bill not approved) it is corrected or cancelled here, with the reason;
 *  - once handed over it is locked — it is taken back first (the posting, the
 *    approval, the payment), then corrected, then handed over again;
 *  - every step is in the corrections log (who, when, why, old → new), and a
 *    changed amount reaches Accounts by itself as a draft JV for the
 *    difference (a cancelled one, as its reversal).
 *
 * Corrections need `transport.edit` (2026-12-03: entering is `transport.manage`,
 * correcting is apart — the HR Head's, not the HR Executive's); taking back an
 * approval or a payment is the approver's (`transport.approve`).
 */
class TmsCorrectionApiController extends ApiController
{
    private const ENTITIES = ['BILL', 'JOB', 'TRIP', 'DUTY', 'RENTAL_BILL', 'DRIVER_PAY', 'ADVANCE'];

    /** A record's corrections, newest first. */
    public function history(string $entity, string $id): JsonResponse
    {
        $this->allow('transport.view');
        abort_unless(in_array($entity, self::ENTITIES, true), 404);

        return ApiResponse::ok(TransportCorrections::history($entity, $id));
    }

    /* ── Maintenance ─────────────────────────────────────────────────── */

    /** A maintenance bill corrected (number, date, workshop, who paid, lines) — only while it is not posted to Accounts. */
    public function editBill(Request $request, string $bill): JsonResponse
    {
        $this->allow('transport.edit');
        $row = $this->closedBill($bill);
        $company = app(TenantContext::class)->companyId();
        $d = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'bill_no' => ['required', 'string', 'max:64'],
            'bill_date' => ['required', 'date'],
            'workshop_id' => ['nullable', Rule::exists('tms_workshops', 'id')->where('company_id', $company)],
            'paid_by' => ['nullable', Rule::in(['COMPANY', 'DRIVER', 'VENDOR'])],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:300'],
            'lines.*.item_name' => ['required', 'string', 'max:255'],
            'lines.*.quantity' => ['nullable', 'numeric', 'min:0'],
            'lines.*.unit' => ['nullable', 'string', 'max:16'],
            'lines.*.amount' => ['required', 'numeric', 'min:0'],
        ]);
        ksort($d['lines']);
        $lines = array_values($d['lines']);
        $oldLines = DB::table('tms_maintenance_bill_lines')->where('bill_id', $row->id)->orderBy('line_no')->get(['item_name', 'quantity', 'unit', 'amount'])
            ->map(fn ($l) => self::lineText((array) $l))->all();
        $before = ['bill_no' => $row->bill_no, 'bill_date' => $row->bill_date?->format('Y-m-d'), 'workshop' => $row->workshop_name, 'paid_by' => $row->paid_by,
            'remarks' => $row->remarks, 'total_amount' => $row->total_amount, 'lines' => $oldLines];
        $workshop = ! empty($d['workshop_id']) ? (string) DB::table('tms_workshops')->where('id', $d['workshop_id'])->value('name') : $row->workshop_name;
        $total = round(array_sum(array_map(fn ($l) => (float) $l['amount'], $lines)), 2);
        DB::transaction(function () use ($row, $d, $lines, $workshop, $total): void {
            TmsMaintenanceBillLine::query()->where('bill_id', $row->id)->delete();
            foreach ($lines as $i => $line) {
                TmsMaintenanceBillLine::query()->create(['bill_id' => $row->id, 'line_no' => $i + 1, 'item_name' => trim($line['item_name']), 'quantity' => $line['quantity'] ?? null,
                    'unit' => $line['unit'] ?? null, 'amount' => $line['amount']]);
            }
            $dateMoved = $row->bill_date?->format('Y-m-d') !== CarbonImmutable::parse($d['bill_date'])->toDateString();
            $row->update(['bill_no' => trim($d['bill_no']), 'bill_date' => $d['bill_date'], 'workshop_id' => $d['workshop_id'] ?? $row->workshop_id, 'workshop_name' => $workshop,
                'paid_by' => $d['paid_by'] ?? $row->paid_by, 'remarks' => $d['remarks'] ?? null, 'total_amount' => $total]
                + ($dateMoved ? ['month_of' => CarbonImmutable::parse($d['bill_date'])->format('F-Y')] : []));
        });
        $row->refresh();
        TransportCorrections::log('BILL', $row->id, $row->job_no ?: $row->bill_no, 'EDIT', $d['reason'], $before, [
            'bill_no' => $row->bill_no, 'bill_date' => $row->bill_date?->format('Y-m-d'), 'workshop' => $row->workshop_name, 'paid_by' => $row->paid_by,
            'remarks' => $row->remarks, 'total_amount' => $row->total_amount, 'lines' => array_map(fn ($l) => self::lineText($l), $lines),
        ], $this->caller()->auditUserId());
        TransportLedger::maintenance($row);

        return ApiResponse::ok(['id' => $row->id, 'total_amount' => (string) $row->total_amount]);
    }

    /** A wrong bill cancelled — it leaves every list and total; its draft JV is reversed. */
    public function cancelBill(Request $request, string $bill): JsonResponse
    {
        $this->allow('transport.edit');
        $row = $this->closedBill($bill);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'];
        $row->update(['status' => 'VOID']);
        TransportCorrections::log('BILL', $row->id, $row->job_no ?: $row->bill_no, 'CANCEL', $reason, ['status' => 'CLOSED', 'total_amount' => $row->total_amount],
            ['status' => 'VOID', 'total_amount' => $row->total_amount], $this->caller()->auditUserId());
        TransportLedger::maintenance($row->fresh());

        return ApiResponse::ok(['status' => 'VOID']);
    }

    /** An open job corrected: its kind, the problem, the odometer. */
    public function editJob(Request $request, string $job): JsonResponse
    {
        $this->allow('transport.edit');
        $row = $this->openJob($job);
        $d = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'kind' => ['required', Rule::in(['PREVENTIVE', 'BREAKDOWN', 'OTHER'])],
            'problem' => ['required', 'string', 'max:2000'],
            'odometer_km' => ['nullable', 'integer', 'min:0', 'max:9999999'],
        ]);
        $before = $row->only(['kind', 'problem', 'odometer_km']);
        $row->update(['kind' => $d['kind'], 'problem' => trim($d['problem']), 'odometer_km' => $d['odometer_km'] ?? null]);
        TransportCorrections::log('JOB', $row->id, $row->job_no, 'EDIT', $d['reason'], $before, $row->only(['kind', 'problem', 'odometer_km']), $this->caller()->auditUserId());

        return ApiResponse::ok(['job_no' => $row->job_no]);
    }

    /** A job opened by mistake cancelled; the vehicle is back in service when no other job is open on it. */
    public function cancelJob(Request $request, string $job): JsonResponse
    {
        $this->allow('transport.edit');
        $row = $this->openJob($job);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'];
        DB::transaction(function () use ($row): void {
            $row->update(['status' => 'VOID']);
            if (! TmsMaintenanceBill::query()->where('vehicle_id', $row->vehicle_id)->where('status', 'OPEN')->exists()) {
                DB::table('tms_vehicles')->where('id', $row->vehicle_id)->where('status', 'MAINTENANCE')->update(['status' => 'AVAILABLE', 'updated_at' => now()]);
            }
        });
        TransportCorrections::log('JOB', $row->id, $row->job_no, 'CANCEL', $reason, ['status' => 'OPEN'], ['status' => 'VOID'], $this->caller()->auditUserId());

        return ApiResponse::ok(['status' => 'VOID']);
    }

    /* ── Trips and days ──────────────────────────────────────────────── */

    /** An ended trip's times (and an office vehicle's km) corrected; the driver's OT and holiday pay worked out again. */
    public function editTrip(Request $request, string $trip): JsonResponse
    {
        $this->allow('transport.edit');
        $row = TmsTrip::query()->where('trip_no', $trip)->first();
        abort_if($row === null, 404);
        if ($row->status !== 'COMPLETED') {
            throw ValidationException::withMessages(['status' => __('transport.fix.v.trip_not_ended')]);
        }
        $own = DB::table('tms_vehicles')->where('id', $row->vehicle_id)->value('ownership') !== 'RENTAL';
        $d = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'started_at' => ['required', 'date'], 'ended_at' => ['required', 'date'],
            'start_km' => [$own ? 'required' : 'nullable', 'integer', 'min:0', 'max:9999999'],
            'end_km' => [$own ? 'required' : 'nullable', 'integer', 'min:0', 'max:9999999'],
        ]);
        [$start, $end] = $this->times($d);
        if ($own && (int) $d['end_km'] < (int) $d['start_km']) {
            throw ValidationException::withMessages(['end_km' => __('transport.trip.v.km_below_start', ['km' => number_format((int) $d['start_km'])])]);
        }
        $this->monthOpen($row->driver_id, $row->vehicle_id, $row->started_at);
        $this->monthOpen($row->driver_id, $row->vehicle_id, $start);
        $before = ['started_at' => $row->started_at, 'ended_at' => $row->ended_at, 'start_km' => $row->start_km, 'end_km' => $row->end_km, 'pay_total' => $row->pay_total];
        DB::transaction(function () use ($row, $d, $start, $end, $own): void {
            $row->fill(['started_at' => $start, 'ended_at' => $end] + ($own ? ['start_km' => (int) $d['start_km'], 'end_km' => (int) $d['end_km']] : []));
            if ($own) {
                $row->fill(TripPay::for($row));
                TmsMeter::bump($row->vehicle_id, (int) $d['end_km'], $start);
            }
            $row->save();
        });
        TransportCorrections::log('TRIP', $row->id, $row->trip_no, 'EDIT', $d['reason'], $before,
            ['started_at' => $row->started_at, 'ended_at' => $row->ended_at, 'start_km' => $row->start_km, 'end_km' => $row->end_km, 'pay_total' => $row->pay_total], $this->caller()->auditUserId());

        return ApiResponse::ok(['trip_no' => $row->trip_no, 'pay_total' => (string) $row->pay_total, 'regenerate' => $this->draftMonth($row->driver_id, $row->vehicle_id, $start)]);
    }

    /** A rental vehicle's ended day corrected: its start and end km and times; the driver's OT worked out again. */
    public function editDuty(Request $request, string $duty): JsonResponse
    {
        $this->allow('transport.edit');
        $row = TmsDuty::query()->find($duty);
        abort_if($row === null, 404);
        if ($row->status !== 'CLOSED') {
            throw ValidationException::withMessages(['status' => __('transport.fix.v.duty_not_ended')]);
        }
        $d = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'started_at' => ['required', 'date'], 'ended_at' => ['required', 'date'],
            'start_km' => ['required', 'integer', 'min:0', 'max:9999999'], 'end_km' => ['required', 'integer', 'min:0', 'max:9999999'],
        ]);
        [$start, $end] = $this->times($d);
        if ((int) $d['end_km'] < (int) $d['start_km']) {
            throw ValidationException::withMessages(['end_km' => __('transport.trip.v.km_below_start', ['km' => number_format((int) $d['start_km'])])]);
        }
        $this->monthOpen($row->driver_id, $row->vehicle_id, $row->started_at);
        $before = ['started_at' => $row->started_at, 'ended_at' => $row->ended_at, 'start_km' => $row->start_km, 'end_km' => $row->end_km, 'pay_total' => $row->pay_total];
        DB::transaction(function () use ($row, $d, $start, $end): void {
            $row->fill(['started_at' => $start, 'ended_at' => $end, 'start_km' => (int) $d['start_km'], 'end_km' => (int) $d['end_km']]);
            $row->fill(TripPay::forDuty($row))->save();
            TmsMeter::bump($row->vehicle_id, (int) $d['end_km'], $start);
        });
        TransportCorrections::log('DUTY', $row->id, TransportTime::local($row->started_at)->format('d/m/Y'), 'EDIT', $d['reason'], $before,
            ['started_at' => $row->started_at, 'ended_at' => $row->ended_at, 'start_km' => $row->start_km, 'end_km' => $row->end_km, 'pay_total' => $row->pay_total], $this->caller()->auditUserId());

        return ApiResponse::ok(['id' => $row->id, 'pay_total' => (string) $row->pay_total, 'regenerate' => $this->draftMonth($row->driver_id, $row->vehicle_id, $start)]);
    }

    /* ── Taking a hand-over back ─────────────────────────────────────── */

    /** A rental bill taken back one step: Paid → Approved (its vendor's fines unpaid again), Approved → Draft. */
    public function reopenRentalBill(Request $request, string $bill): JsonResponse
    {
        $this->allow('transport.approve');
        $row = TmsRentalBill::query()->where('bill_no', $bill)->first();
        abort_if($row === null, 404);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'];
        $before = ['status' => $row->status, 'paid_on' => $row->paid_on];
        DB::transaction(function () use ($row): void {
            if ($row->status === 'PAID') {
                TmsFine::query()->where('rental_bill_id', $row->id)->where('status', 'PAID')->update(['status' => 'UNPAID', 'paid_on' => null]);
                $row->update(['status' => 'APPROVED', 'paid_on' => null]);
            } elseif ($row->status === 'APPROVED') {
                $row->update(['status' => 'DRAFT', 'approved_by' => null, 'approved_at' => null]);
            } else {
                throw ValidationException::withMessages(['reason' => __('transport.fix.v.nothing_to_reopen')]);
            }
        });
        TransportCorrections::log('RENTAL_BILL', $row->id, $row->bill_no, 'REOPEN', $reason, $before, ['status' => $row->status, 'paid_on' => $row->paid_on], $this->caller()->auditUserId());
        TransportLedger::rentalBill($row->fresh());

        return ApiResponse::ok(['status' => $row->status]);
    }

    /** A driver's month taken back one step: Paid → Approved, Approved → Draft — not once it has gone to HR Payroll. */
    public function reopenDriverPay(Request $request, string $pay): JsonResponse
    {
        $this->allow('transport.approve');
        $row = TmsDriverPay::query()->find($pay);
        abort_if($row === null, 404);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'];
        if ($row->payroll_sent_at !== null) {
            throw ValidationException::withMessages(['reason' => __('transport.fix.v.in_payroll')]);
        }
        $before = ['status' => $row->status, 'paid_on' => $row->paid_on, 'payment_method' => $row->payment_method];
        if ($row->status === 'PAID') {
            $row->update(['status' => 'APPROVED', 'paid_on' => null, 'payment_method' => null, 'payment_ref' => null]);
        } elseif ($row->status === 'APPROVED') {
            $row->update(['status' => 'DRAFT', 'approved_by' => null, 'approved_at' => null]);
        } else {
            throw ValidationException::withMessages(['reason' => __('transport.fix.v.nothing_to_reopen')]);
        }
        $ref = DB::table('tms_drivers')->where('id', $row->driver_id)->value('name').' '.$row->month;
        TransportCorrections::log('DRIVER_PAY', $row->id, $ref, 'REOPEN', $reason, $before, ['status' => $row->status, 'paid_on' => $row->paid_on, 'payment_method' => $row->payment_method], $this->caller()->auditUserId());
        TransportLedger::driverPay($row->fresh());

        return ApiResponse::ok(['status' => $row->status]);
    }

    /** A settled cash advance opened again, to correct its lines; settling it again works it out afresh. */
    public function reopenAdvance(Request $request, string $advance): JsonResponse
    {
        $this->allow('transport.approve');
        $row = TmsAdvance::query()->where('advance_no', $advance)->first();
        abort_if($row === null, 404);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'];
        if ($row->status !== 'SETTLED') {
            throw ValidationException::withMessages(['reason' => __('transport.fix.v.nothing_to_reopen')]);
        }
        $before = ['status' => $row->status, 'spent' => $row->spent, 'balance' => $row->balance, 'settled_on' => $row->settled_on];
        $row->update(['status' => 'OPEN', 'settled_on' => null, 'settled_by' => null]);
        TransportCorrections::log('ADVANCE', $row->id, $row->advance_no, 'REOPEN', $reason, $before, ['status' => 'OPEN', 'spent' => $row->spent, 'balance' => $row->balance, 'settled_on' => null], $this->caller()->auditUserId());
        TransportLedger::advance($row->fresh());

        return ApiResponse::ok(['status' => 'OPEN']);
    }

    /* ── Helpers ─────────────────────────────────────────────────────── */

    /** A closed bill of this company that is still Transport's (not posted to Accounts). */
    private function closedBill(string $id): TmsMaintenanceBill
    {
        $row = TmsMaintenanceBill::query()->whereKey($id)->first();
        abort_if($row === null, 404);
        if ($row->status !== 'CLOSED') {
            throw ValidationException::withMessages(['reason' => __('transport.fix.v.bill_not_closed')]);
        }
        if (DB::table('tms_maintenance_bills')->where('id', $row->id)->value('posting_status') === 'POSTED') {
            throw ValidationException::withMessages(['reason' => __('transport.fix.v.bill_posted')]);
        }

        return $row;
    }

    private function openJob(string $no): TmsMaintenanceBill
    {
        $row = TmsMaintenanceBill::query()->where('job_no', $no)->first();
        abort_if($row === null, 404);
        if ($row->status !== 'OPEN') {
            throw ValidationException::withMessages(['reason' => __('transport.fix.v.job_not_open')]);
        }

        return $row;
    }

    /**
     * The corrected start and end, read in Dhaka time.
     *
     * @param  array<string, mixed>  $d
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function times(array $d): array
    {
        $start = CarbonImmutable::instance(TransportTime::fromLocal($d['started_at']));
        $end = CarbonImmutable::instance(TransportTime::fromLocal($d['ended_at']));
        if ($end->lessThan($start)) {
            throw ValidationException::withMessages(['ended_at' => __('transport.trip.v.end_after_start')]);
        }

        return [$start, $end];
    }

    /** The month's pay of the driver and the rental bill of the vehicle must not be approved yet (take them back first). */
    private function monthOpen(string $driverId, string $vehicleId, mixed $at): void
    {
        $month = TransportTime::local(CarbonImmutable::parse($at))->format('Y-m');
        if (DB::table('tms_driver_pays')->where('driver_id', $driverId)->where('month', $month)->whereIn('status', ['APPROVED', 'PAID'])->exists()) {
            throw ValidationException::withMessages(['reason' => __('transport.fix.v.pay_approved', ['month' => $month])]);
        }
        if (DB::table('tms_rental_bills')->where('vehicle_id', $vehicleId)->where('month', $month)->whereIn('status', ['APPROVED', 'PAID'])->exists()) {
            throw ValidationException::withMessages(['reason' => __('transport.fix.v.rent_approved', ['month' => $month])]);
        }
    }

    /** Whether a draft month (driver pay or rental bill) now needs generating again. */
    private function draftMonth(string $driverId, string $vehicleId, CarbonImmutable $at): bool
    {
        $month = TransportTime::local($at)->format('Y-m');

        return DB::table('tms_driver_pays')->where('driver_id', $driverId)->where('month', $month)->exists()
            || DB::table('tms_rental_bills')->where('vehicle_id', $vehicleId)->where('month', $month)->exists();
    }

    /** @param array<string, mixed> $l */
    private static function lineText(array $l): string
    {
        $qty = $l['quantity'] ?? null;

        return trim(($l['item_name'] ?? '').($qty !== null && $qty !== '' ? ' × '.rtrim(rtrim(number_format((float) $qty, 3, '.', ''), '0'), '.').' '.($l['unit'] ?? '') : '')).' = '.number_format((float) ($l['amount'] ?? 0), 2, '.', '');
    }
}
