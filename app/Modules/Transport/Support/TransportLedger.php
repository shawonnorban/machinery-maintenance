<?php

declare(strict_types=1);

namespace App\Modules\Transport\Support;

use App\Modules\Accounting\Services\LedgerPoster;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Transport's costs on Finance & Ledger (AnnotechERP 39, step 5; the plan's
 * "approved costs → draft JV"). Each cost becomes a draft journal voucher on
 * its GL source (Access Control → Ledger Integration Setup) for Finance to
 * check and post — maker-checker holds, as for Machinery (LedgerPoster):
 *  - a fuel fill, when saved (TMS_FUEL);
 *  - a maintenance job closed with a bill the company pays (TMS_MAINTENANCE);
 *  - a rental vendor's monthly bill, when approved (TMS_RENT);
 *  - a rental driver's monthly night bill and OT, when approved — a company
 *    driver's goes with his salary through HR Payroll (TMS_DRIVER_PAY);
 *  - a trip expense, and an advance's other spending when it is settled
 *    (TMS_TRIP_EXPENSE);
 *  - a traffic fine the company pays, when paid (TMS_FINE);
 *  - a vehicle paper's cost, when written (TMS_PAPERS).
 * Only what moved since the last voucher is posted, so a correction posts the
 * difference and a removal reverses it. The cash advance itself is not
 * posted: what it paid for is, on its own record. Records brought over from
 * norbangroup-erp are history and are not posted. A failure is reported and
 * never stops the Transport save.
 */
final class TransportLedger
{
    public static function fuel(Model $f): void
    {
        $reg = self::reg($f->getAttribute('vehicle_id'));
        self::post('tms_fuel', $f, 'TMS_FUEL', (string) $f->getAttribute('amount'), self::day($f->getAttribute('filled_at')),
            [$reg, $f->getAttribute('litres').' × '.$f->getAttribute('unit_price'), $f->getAttribute('station')], null, $f->getAttribute('created_by'));
    }

    public static function maintenance(Model $job): void
    {
        $paid = $job->getAttribute('status') === 'CLOSED' && $job->getAttribute('paid_by') === 'COMPANY' && $job->getAttribute('source') === 'MANUAL';
        $date = $job->getAttribute('bill_date') ? CarbonImmutable::parse($job->getAttribute('bill_date'))->toDateString() : self::day($job->getAttribute('closed_at'));
        self::post('tms_maintenance', $job, 'TMS_MAINTENANCE', $paid ? (string) $job->getAttribute('total_amount') : '0', $date,
            [$job->getAttribute('job_no'), self::reg($job->getAttribute('vehicle_id')), $job->getAttribute('workshop_name')], $job->getAttribute('bill_no'), $job->getAttribute('closed_by'));
    }

    public static function rentalBill(Model $bill): void
    {
        $vendor = DB::table('tms_vendors')->where('id', $bill->getAttribute('vendor_id'))->value('name');
        $live = in_array($bill->getAttribute('status'), ['APPROVED', 'PAID'], true);
        self::post('tms_rental_bill', $bill, 'TMS_RENT', $live ? (string) $bill->getAttribute('total') : '0', self::monthEnd((string) $bill->getAttribute('month')),
            [$bill->getAttribute('bill_no'), $vendor, self::reg($bill->getAttribute('vehicle_id')), $bill->getAttribute('month')], $bill->getAttribute('vendor_bill_no') ?: $bill->getAttribute('bill_no'), $bill->getAttribute('approved_by'));
    }

    public static function driverPay(Model $pay): void
    {
        $driver = DB::table('tms_drivers')->where('id', $pay->getAttribute('driver_id'))->first(['name', 'driver_type']);
        $live = $driver?->driver_type === 'RENTAL' && in_array($pay->getAttribute('status'), ['APPROVED', 'PAID'], true);
        self::post('tms_driver_pay', $pay, 'TMS_DRIVER_PAY', $live ? (string) $pay->getAttribute('total') : '0', self::monthEnd((string) $pay->getAttribute('month')),
            [$driver?->name, $pay->getAttribute('month')], null, $pay->getAttribute('approved_by'));
    }

    public static function tripExpense(Model $e, bool $gone = false): void
    {
        $trip = DB::table('tms_trips')->where('id', $e->getAttribute('trip_id'))->first(['trip_no', 'vehicle_id', 'started_at']);
        self::post('tms_trip_expense', $e, 'TMS_TRIP_EXPENSE', $gone ? '0' : (string) $e->getAttribute('amount'), self::day($trip?->started_at ?? now()),
            [$trip?->trip_no, self::reg($trip?->vehicle_id), $e->getAttribute('kind'), $e->getAttribute('note')], $trip?->trip_no, $e->getAttribute('created_by'));
    }

    /** A settled advance's own lines (food, repair on the road …); its fills and trip expenses post on their records. */
    public static function advance(Model $a): void
    {
        $lines = $a->getAttribute('status') === 'SETTLED' ? (string) DB::table('tms_advance_lines')->where('advance_id', $a->getKey())->sum('amount') : '0';
        $driver = DB::table('tms_drivers')->where('id', $a->getAttribute('driver_id'))->value('name');
        self::post('tms_advance', $a, 'TMS_TRIP_EXPENSE', $lines, $a->getAttribute('settled_on') ? CarbonImmutable::parse($a->getAttribute('settled_on'))->toDateString() : self::day(now()),
            [$a->getAttribute('advance_no'), $driver, $a->getAttribute('purpose')], $a->getAttribute('advance_no'), $a->getAttribute('settled_by'));
    }

    public static function fine(Model $fine): void
    {
        $paid = $fine->getAttribute('status') === 'PAID' && $fine->getAttribute('payer') === 'COMPANY';
        $date = $fine->getAttribute('paid_on') ?? $fine->getAttribute('case_date');
        self::post('tms_fine', $fine, 'TMS_FINE', $paid ? (string) $fine->getAttribute('amount') : '0', CarbonImmutable::parse($date)->toDateString(),
            [$fine->getAttribute('case_no'), self::reg($fine->getAttribute('vehicle_id')), $fine->getAttribute('reason')], $fine->getAttribute('case_no'), null);
    }

    public static function paper(Model $paper): void
    {
        $date = $paper->getAttribute('issue_date') ?? $paper->getAttribute('created_at') ?? now();
        self::post('tms_paper', $paper, 'TMS_PAPERS', (string) ($paper->getAttribute('cost') ?? '0'), CarbonImmutable::parse($date)->toDateString(),
            [self::reg($paper->getAttribute('vehicle_id')), $paper->getAttribute('paper_type'), $paper->getAttribute('reference_no')], $paper->getAttribute('reference_no'), $paper->getAttribute('created_by'));
    }

    /** @param list<string|null> $narration */
    private static function post(string $type, Model $row, string $ref, string $target, string $date, array $narration, ?string $billNo, ?string $user): void
    {
        try {
            app(LedgerPoster::class)->sync((string) $row->getAttribute('company_id'), $type, (string) $row->getKey(), $ref, $target === '' ? '0' : $target, $date, $narration, $billNo, $user);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private static function reg(?string $vehicleId): ?string
    {
        return $vehicleId ? DB::table('tms_vehicles')->where('id', $vehicleId)->value('reg_no') : null;
    }

    /** The Dhaka day of a stored (UTC) time. */
    private static function day(CarbonInterface|string|null $at): string
    {
        $time = $at instanceof CarbonInterface ? $at : CarbonImmutable::parse($at ?? 'now', 'UTC');

        return $time->copy()->setTimezone(TransportTime::TZ)->toDateString();
    }

    /** A month's bill falls on its last day — or today, while the month runs. */
    private static function monthEnd(string $month): string
    {
        $end = CarbonImmutable::parse($month.'-01')->endOfMonth()->toDateString();

        return min($end, TransportTime::today());
    }
}
