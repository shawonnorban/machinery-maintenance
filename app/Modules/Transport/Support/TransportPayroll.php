<?php

declare(strict_types=1);

namespace App\Modules\Transport\Support;

use App\Modules\HrPayroll\Support\SalaryBook;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Transport → HR Payroll (AnnotechERP 39, step 5). A company driver is paid
 * with his salary: for a month, each approved Driver Pay of a company driver
 * goes to the month's pay period as allowances — "Transport Night Bill",
 * "Transport Holiday Duty" (and "Transport OT" should there be any) — and an
 * unpaid traffic fine he pays goes as a "Traffic Fine" deduction, the fine
 * then counting as paid. Lines are filed against the HR employee (drivers
 * seldom have a login) and marked as Transport's, so sending again replaces
 * them. A closed pay period takes nothing.
 *
 * So that a holiday is not paid twice (plan §9 #13), the days a driver has
 * holiday pay from Transport and OT in HR's daily salary as well are listed
 * for HR to look at; nothing is held back.
 */
final class TransportPayroll
{
    /** Pay element code => English name. */
    public const ELEMENTS = [
        'TMS_NIGHT' => 'Transport Night Bill',
        'TMS_HOLIDAY' => 'Transport Holiday Duty',
        'TMS_OT' => 'Transport OT',
        'TMS_FINE' => 'Traffic Fine',
    ];

    /**
     * @return array{period: string, pays: int, fines: int, allowance: float, deduction: float, no_employee: list<string>, overlaps: list<array{driver: string, date: string}>}
     */
    public static function send(string $companyId, string $month): array
    {
        $period = (new SalaryBook($companyId))->periodFor($month);
        if ($period === null) {
            throw ValidationException::withMessages(['month' => __('transport.payroll.v.no_period', ['month' => $month])]);
        }
        if ($period->closed) {
            throw ValidationException::withMessages(['month' => __('transport.payroll.v.closed', ['period' => $period->period_no])]);
        }
        $elements = self::elements($companyId);
        $from = CarbonImmutable::parse($month.'-01');
        $to = $from->endOfMonth();

        $pays = DB::table('tms_driver_pays as p')->join('tms_drivers as d', 'd.id', '=', 'p.driver_id')
            ->where('p.company_id', $companyId)->where('p.month', $month)->where('d.driver_type', 'COMPANY')->whereIn('p.status', ['APPROVED', 'PAID'])
            ->get(['p.id', 'p.driver_id', 'p.night_bill', 'p.holiday_bill', 'p.ot_amount', 'd.name', 'd.employee_id']);
        $fines = DB::table('tms_fines as f')->join('tms_drivers as d', 'd.id', '=', 'f.driver_id')
            ->where('f.company_id', $companyId)->where('f.payer', 'DRIVER')->where('d.driver_type', 'COMPANY')
            ->where(fn ($q) => $q->where('f.status', 'UNPAID')->orWhere('f.pay_period_id', $period->id))
            ->whereDate('f.case_date', '<=', $to->toDateString())
            ->get(['f.id', 'f.case_no', 'f.amount', 'd.name', 'd.employee_id']);

        $noEmployee = $pays->merge($fines)->whereNull('employee_id')->pluck('name')->unique()->values()->all();
        $out = ['period' => $period->period_no, 'pays' => 0, 'fines' => 0, 'allowance' => 0.0, 'deduction' => 0.0, 'no_employee' => $noEmployee, 'overlaps' => []];

        DB::transaction(function () use ($companyId, $period, $elements, $pays, $fines, &$out): void {
            $now = now();
            foreach ($pays->whereNotNull('employee_id') as $p) {
                foreach (['TMS_NIGHT' => $p->night_bill, 'TMS_HOLIDAY' => $p->holiday_bill, 'TMS_OT' => $p->ot_amount] as $code => $amount) {
                    $out['allowance'] += self::line('hr_allowances', $companyId, $period->id, $elements[$code], $p->employee_id, (float) $amount, "{$p->id}:{$code}", $now);
                }
                DB::table('tms_driver_pays')->where('id', $p->id)->update(['pay_period_id' => $period->id, 'payroll_sent_at' => $now, 'updated_at' => $now]);
                $out['pays']++;
            }
            foreach ($fines->whereNotNull('employee_id') as $f) {
                $out['deduction'] += self::line('hr_deductions', $companyId, $period->id, $elements['TMS_FINE'], $f->employee_id, (float) $f->amount, "{$f->id}:TMS_FINE", $now);
                // Taken from his salary: the fine is settled with the pay day.
                DB::table('tms_fines')->where('id', $f->id)->update(['status' => 'PAID', 'paid_on' => $period->pay_date, 'pay_period_id' => $period->id, 'payroll_sent_at' => $now, 'updated_at' => $now]);
                $out['fines']++;
            }
        });

        $out['allowance'] = round($out['allowance'], 2);
        $out['deduction'] = round($out['deduction'], 2);
        $out['overlaps'] = self::overlaps($companyId, $from, $to);

        return $out;
    }

    /** The days a company driver has Transport holiday pay and HR OT too. */
    private static function overlaps(string $companyId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $fromUtc = CarbonImmutable::parse($from->toDateString(), TransportTime::TZ)->utc();
        $toUtc = CarbonImmutable::parse($to->toDateString(), TransportTime::TZ)->addDay()->utc();
        $days = DB::table('tms_trips as t')->join('tms_drivers as d', 'd.id', '=', 't.driver_id')
            ->where('t.company_id', $companyId)->where('t.status', 'COMPLETED')->where('t.holiday_bill', '>', 0)->where('d.driver_type', 'COMPANY')->whereNotNull('d.employee_id')
            ->where('t.started_at', '>=', $fromUtc)->where('t.started_at', '<', $toUtc)->get(['d.name', 'd.employee_id', 't.started_at'])
            ->map(fn ($r) => ['driver' => $r->name, 'employee_id' => $r->employee_id, 'date' => CarbonImmutable::parse($r->started_at, 'UTC')->setTimezone(TransportTime::TZ)->toDateString()])
            ->unique(fn ($r) => $r['employee_id'].$r['date']);

        return $days->filter(fn ($r) => DB::table('hr_daily_salaries')->where('employee_id', $r['employee_id'])->whereDate('date', $r['date'])->where('ot_hours', '>', 0)->exists())
            ->map(fn ($r) => ['driver' => $r['driver'], 'date' => $r['date']])->values()->all();
    }

    /** One allowance / deduction line, replaced when sent again; nothing (and none kept) for nought. */
    private static function line(string $table, string $companyId, string $periodId, string $elementId, string $employeeId, float $amount, string $ref, $now): float
    {
        $existing = DB::table($table)->where('company_id', $companyId)->where('source', 'TRANSPORT')->where('source_ref', $ref)->first(['id']);
        if (round($amount, 2) <= 0) {
            if ($existing) {
                DB::table($table)->where('id', $existing->id)->delete();
            }

            return 0.0;
        }
        $values = ['pay_period_id' => $periodId, 'pay_element_id' => $elementId, 'employee_id' => $employeeId, 'user_id' => null, 'amount' => round($amount, 2), 'updated_at' => $now];
        $existing
            ? DB::table($table)->where('id', $existing->id)->update($values)
            : DB::table($table)->insert($values + ['id' => (string) Str::ulid(), 'company_id' => $companyId, 'source' => 'TRANSPORT', 'source_ref' => $ref, 'created_at' => $now]);

        return round($amount, 2);
    }

    /** @return array<string, string> code => the company's pay element id, made when missing */
    private static function elements(string $companyId): array
    {
        $out = [];
        foreach (self::ELEMENTS as $code => $name) {
            $id = DB::table('hr_pay_elements')->where('company_id', $companyId)->where('code', $code)->value('id');
            if (! $id) {
                $id = (string) Str::ulid();
                DB::table('hr_pay_elements')->insert(['id' => $id, 'company_id' => $companyId, 'code' => $code, 'name' => $name, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
            $out[$code] = $id;
        }

        return $out;
    }
}
