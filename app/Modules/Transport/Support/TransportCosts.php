<?php

declare(strict_types=1);

namespace App\Modules\Transport\Support;

use App\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Transport's reports (AnnotechERP 39, step 5): what each vehicle cost over a
 * span and per km, the fuel it burnt, each driver's work and pay, and which
 * department used the vehicles. Every amount is read from its own record:
 *  - fuel fills (by the day filled); maintenance bills the company pays,
 *    the imported ones included (by bill date); rental bills approved or
 *    paid (by their month); the drivers' night bill, holiday pay and OT as
 *    earned on each trip and daily duty; trip expenses and an advance's other
 *    spending; fines the company pays; paper costs (by issue date);
 *  - depreciation: an own vehicle's yearly straight-line depreciation for the
 *    days of the span it was in the fleet (bought, not yet disposed).
 * Km are the trips' (office vehicles) and the daily duties' (rental).
 */
final class TransportCosts
{
    public const KINDS = ['fuel', 'maintenance', 'rent', 'driver_pay', 'expenses', 'fines', 'papers', 'depreciation'];

    /** (value − salvage) ÷ years, or null when the vehicle's value or life is not known. */
    public static function yearlyDepreciation(mixed $value, mixed $salvage, mixed $years): ?string
    {
        if (! $years || ! $value || (float) $value <= 0) {
            return null;
        }

        return number_format(max(0, (float) $value - (float) ($salvage ?? 0)) / (int) $years, 2, '.', '');
    }

    /**
     * Each vehicle's costs by kind over [from, to] (Dhaka days), its km and cost per km.
     *
     * @return list<array<string, mixed>>
     */
    public static function byVehicle(string $from, string $to): array
    {
        [$fromUtc, $toUtc] = self::utc($from, $to);
        $vehicles = self::q('tms_vehicles')->orderBy('reg_no')
            ->get(['id', 'reg_no', 'name', 'category', 'ownership', 'status', 'purchase_date', 'purchase_value', 'salvage_value', 'useful_life_years', 'disposed_on']);
        $sum = fn (Collection $rows) => $rows->pluck('s', 'vehicle_id');

        $fuel = $sum(self::q('tms_fuel_entries')->whereBetween('filled_at', [$fromUtc, $toUtc])->groupBy('vehicle_id')->selectRaw('vehicle_id, sum(amount) as s')->get());
        $litres = self::q('tms_fuel_entries')->whereBetween('filled_at', [$fromUtc, $toUtc])->groupBy('vehicle_id')->selectRaw('vehicle_id, sum(litres) as s')->pluck('s', 'vehicle_id');
        $maint = $sum(self::q('tms_maintenance_bills')->where('status', 'CLOSED')->where(fn ($q) => $q->whereNull('paid_by')->orWhere('paid_by', 'COMPANY'))
            ->whereBetween('bill_date', [$from, $to])->groupBy('vehicle_id')->selectRaw('vehicle_id, sum(total_amount) as s')->get());
        $rent = $sum(self::q('tms_rental_bills')->whereIn('status', ['APPROVED', 'PAID'])->whereBetween('month', [substr($from, 0, 7), substr($to, 0, 7)])
            ->groupBy('vehicle_id')->selectRaw('vehicle_id, sum(total) as s')->get());
        $tripPay = $sum(self::q('tms_trips')->where('status', 'COMPLETED')->whereBetween('started_at', [$fromUtc, $toUtc])->groupBy('vehicle_id')->selectRaw('vehicle_id, sum(pay_total) as s')->get());
        $dutyPay = $sum(self::q('tms_duties')->where('status', 'CLOSED')->whereBetween('duty_date', [$from, $to])->groupBy('vehicle_id')->selectRaw('vehicle_id, sum(pay_total) as s')->get());
        $expenses = $sum(self::q('tms_trip_expenses', 'e')->join('tms_trips as t', 't.id', '=', 'e.trip_id')->whereBetween('t.started_at', [$fromUtc, $toUtc])
            ->groupBy('t.vehicle_id')->selectRaw('t.vehicle_id as vehicle_id, sum(e.amount) as s')->get());
        $advLines = $sum(self::q('tms_advance_lines', 'l')->join('tms_advances as a', 'a.id', '=', 'l.advance_id')->whereNotNull('a.vehicle_id')->whereBetween('l.spent_on', [$from, $to])
            ->groupBy('a.vehicle_id')->selectRaw('a.vehicle_id as vehicle_id, sum(l.amount) as s')->get());
        $fines = $sum(self::q('tms_fines')->where('payer', 'COMPANY')->whereBetween('case_date', [$from, $to])->groupBy('vehicle_id')->selectRaw('vehicle_id, sum(amount) as s')->get());
        $papers = $sum(self::q('tms_vehicle_papers')->whereNotNull('cost')->whereBetween('issue_date', [$from, $to])->groupBy('vehicle_id')->selectRaw('vehicle_id, sum(cost) as s')->get());
        $tripKm = $sum(self::q('tms_trips')->where('status', 'COMPLETED')->whereNotNull('end_km')->whereNotNull('start_km')->whereBetween('started_at', [$fromUtc, $toUtc])
            ->groupBy('vehicle_id')->selectRaw('vehicle_id, sum(greatest(0, end_km - start_km)) as s')->get());
        $dutyKm = $sum(self::q('tms_duties')->where('status', 'CLOSED')->whereNotNull('end_km')->whereBetween('duty_date', [$from, $to])
            ->groupBy('vehicle_id')->selectRaw('vehicle_id, sum(greatest(0, end_km - start_km)) as s')->get());
        $trips = self::q('tms_trips')->where('status', 'COMPLETED')->whereBetween('started_at', [$fromUtc, $toUtc])->groupBy('vehicle_id')->selectRaw('vehicle_id, count(*) as s')->pluck('s', 'vehicle_id');

        $rows = [];
        foreach ($vehicles as $v) {
            $c = [
                'fuel' => (float) ($fuel[$v->id] ?? 0), 'maintenance' => (float) ($maint[$v->id] ?? 0), 'rent' => (float) ($rent[$v->id] ?? 0),
                'driver_pay' => (float) ($tripPay[$v->id] ?? 0) + (float) ($dutyPay[$v->id] ?? 0), 'expenses' => (float) ($expenses[$v->id] ?? 0) + (float) ($advLines[$v->id] ?? 0),
                'fines' => (float) ($fines[$v->id] ?? 0), 'papers' => (float) ($papers[$v->id] ?? 0), 'depreciation' => self::depreciation($v, $from, $to),
            ];
            $km = (int) ($tripKm[$v->id] ?? 0) + (int) ($dutyKm[$v->id] ?? 0);
            $total = array_sum($c);
            if ($total == 0 && $km === 0 && $v->status === 'DISPOSED') {
                continue;
            }
            $rows[] = ['vehicle_id' => $v->id, 'reg_no' => $v->reg_no, 'vehicle' => $v->name, 'category' => $v->category, 'ownership' => $v->ownership, 'status' => $v->status,
                'trips' => (int) ($trips[$v->id] ?? 0), 'km' => $km, 'litres' => round((float) ($litres[$v->id] ?? 0), 2)]
                + array_map(fn ($n) => round($n, 2), $c)
                + ['total' => round($total, 2), 'per_km' => $km > 0 ? round($total / $km, 2) : null];
        }

        // The costliest first; those with nothing in the span last, by number.
        usort($rows, fn (array $a, array $b) => [$b['total'], $a['reg_no']] <=> [$a['total'], $b['reg_no']]);

        return $rows;
    }

    /**
     * The costs by kind, month by month, over [from, to].
     *
     * @return list<array<string, mixed>>
     */
    public static function byMonth(string $from, string $to): array
    {
        $out = [];
        $cursor = CarbonImmutable::parse($from)->startOfMonth();
        $last = CarbonImmutable::parse($to);
        while ($cursor->lessThanOrEqualTo($last)) {
            $a = max($from, $cursor->toDateString());
            $b = min($to, $cursor->endOfMonth()->toDateString());
            $rows = collect(self::byVehicle($a, $b));
            $row = ['month' => $cursor->format('Y-m'), 'km' => $rows->sum('km'), 'trips' => $rows->sum('trips')];
            foreach (self::KINDS as $k) {
                $row[$k] = round((float) $rows->sum($k), 2);
            }
            $row['total'] = round((float) $rows->sum('total'), 2);
            $row['per_km'] = $row['km'] > 0 ? round($row['total'] / $row['km'], 2) : null;
            $out[] = $row;
            $cursor = $cursor->addMonth();
        }

        return $out;
    }

    /**
     * Each vehicle's fills over [from, to]: litres, amount, the km between its first and last fill and the km a litre against its norm.
     *
     * @return list<array<string, mixed>>
     */
    public static function fuel(string $from, string $to): array
    {
        [$fromUtc, $toUtc] = self::utc($from, $to);
        $rows = self::q('tms_fuel_entries', 'f')->join('tms_vehicles as v', 'v.id', '=', 'f.vehicle_id')->whereBetween('f.filled_at', [$fromUtc, $toUtc])
            ->groupBy('f.vehicle_id', 'v.reg_no', 'v.name', 'v.fuel_type', 'v.km_per_litre_norm')
            ->selectRaw('f.vehicle_id, v.reg_no, v.name, v.fuel_type, v.km_per_litre_norm, count(*) as fills, sum(f.litres) as litres, sum(f.amount) as amount,
                sum(coalesce(f.km_since, 0)) as km, sum(case when f.km_since is not null then f.litres else 0 end) as measured_litres, sum(case when f.low then 1 else 0 end) as low')
            ->orderBy('v.reg_no')->get();

        return $rows->map(fn ($r) => [
            'vehicle_id' => $r->vehicle_id, 'reg_no' => $r->reg_no, 'vehicle' => $r->name, 'fuel_type' => $r->fuel_type, 'fills' => (int) $r->fills,
            'litres' => round((float) $r->litres, 2), 'amount' => round((float) $r->amount, 2), 'km' => (int) $r->km,
            'km_per_litre' => (float) $r->measured_litres > 0 ? round((int) $r->km / (float) $r->measured_litres, 2) : null,
            'norm' => $r->km_per_litre_norm !== null ? (float) $r->km_per_litre_norm : null, 'low' => (int) $r->low,
            'per_km' => (int) $r->km > 0 ? round((float) $r->amount / (int) $r->km, 2) : null,
        ])->values()->all();
    }

    /**
     * Each driver over [from, to]: trips, daily duties, duty hours, km, pay earned, fines on him, advances open.
     *
     * @return list<array<string, mixed>>
     */
    public static function drivers(string $from, string $to): array
    {
        [$fromUtc, $toUtc] = self::utc($from, $to);
        $trips = self::q('tms_trips')->where('status', 'COMPLETED')->whereBetween('started_at', [$fromUtc, $toUtc])->groupBy('driver_id')
            ->selectRaw('driver_id, count(*) as n, sum(duty_minutes) as mins, sum(greatest(0, coalesce(end_km, 0) - coalesce(start_km, 0))) as km, sum(night_bill) as night, sum(holiday_bill) as holiday, sum(ot_amount) as ot')
            ->get()->keyBy('driver_id');
        $duties = self::q('tms_duties')->where('status', 'CLOSED')->whereBetween('duty_date', [$from, $to])->groupBy('driver_id')
            ->selectRaw('driver_id, count(*) as n, sum(duty_minutes) as mins, sum(greatest(0, coalesce(end_km, 0) - start_km)) as km, sum(holiday_bill) as holiday, sum(ot_amount) as ot')
            ->get()->keyBy('driver_id');
        $fines = self::q('tms_fines')->whereBetween('case_date', [$from, $to])->groupBy('driver_id')->selectRaw('driver_id, count(*) as n, sum(amount) as s')->get()->keyBy('driver_id');
        $open = self::q('tms_advances')->where('status', 'OPEN')->groupBy('driver_id')->selectRaw('driver_id, sum(amount) as s')->pluck('s', 'driver_id');

        return self::q('tms_drivers')->orderBy('driver_type')->orderBy('name')->get(['id', 'name', 'driver_type', 'phone', 'active'])
            ->map(function ($d) use ($trips, $duties, $fines, $open): ?array {
                $t = $trips[$d->id] ?? null;
                $u = $duties[$d->id] ?? null;
                $f = $fines[$d->id] ?? null;
                if (! $t && ! $u && ! $f && ! isset($open[$d->id]) && ! $d->active) {
                    return null;
                }
                $night = (float) ($t->night ?? 0);
                $holiday = (float) ($t->holiday ?? 0) + (float) ($u->holiday ?? 0);
                $ot = (float) ($t->ot ?? 0) + (float) ($u->ot ?? 0);

                return ['driver_id' => $d->id, 'driver' => $d->name, 'driver_type' => $d->driver_type, 'phone' => $d->phone,
                    'trips' => (int) ($t->n ?? 0), 'duties' => (int) ($u->n ?? 0), 'duty_hours' => round(((int) ($t->mins ?? 0) + (int) ($u->mins ?? 0)) / 60, 1),
                    'km' => (int) ($t->km ?? 0) + (int) ($u->km ?? 0), 'night_bill' => round($night, 2), 'holiday_bill' => round($holiday, 2), 'ot_amount' => round($ot, 2),
                    'pay_total' => round($night + $holiday + $ot, 2), 'fines' => (int) ($f->n ?? 0), 'fine_amount' => round((float) ($f->s ?? 0), 2),
                    'open_advance' => round((float) ($open[$d->id] ?? 0), 2)];
            })->filter()->values()->all();
    }

    /**
     * Who used the vehicles over [from, to], by the requester's department: requests, people, trips, and the trips' km shared among their requests.
     *
     * @return list<array<string, mixed>>
     */
    public static function departments(string $from, string $to): array
    {
        [$fromUtc, $toUtc] = self::utc($from, $to);
        $rows = self::q('tms_requests', 'r')->leftJoin('hr_employees as e', 'e.id', '=', 'r.employee_id')->leftJoin('departments as d', 'd.id', '=', 'e.department_id')
            ->leftJoin('tms_trips as t', 't.id', '=', 'r.trip_id')
            ->whereBetween('r.depart_at', [$fromUtc, $toUtc])->whereNotIn('r.status', ['REJECTED', 'CANCELLED'])
            ->get(['r.id', 'r.status', 'r.passengers', 'r.trip_id', 'd.name as department', 't.status as trip_status', 't.start_km', 't.end_km']);
        $share = $rows->whereNotNull('trip_id')->groupBy('trip_id')->map->count();

        return $rows->groupBy(fn ($r) => $r->department ?? '')->map(function (Collection $g, string $dept) use ($share): array {
            $km = $g->filter(fn ($r) => $r->trip_status === 'COMPLETED' && $r->end_km !== null && $r->start_km !== null)
                ->sum(fn ($r) => max(0, (int) $r->end_km - (int) $r->start_km) / max(1, $share[$r->trip_id] ?? 1));

            return ['department' => $dept === '' ? null : $dept, 'requests' => $g->count(), 'completed' => $g->where('status', 'COMPLETED')->count(),
                'pending' => $g->where('status', 'PENDING')->count(), 'passengers' => (int) $g->sum('passengers'),
                'trips' => $g->whereNotNull('trip_id')->pluck('trip_id')->unique()->count(), 'km' => (int) round($km)];
        })->sortByDesc('requests')->values()->all();
    }

    /** The own vehicle's depreciation for the days of [from, to] it was in the fleet. */
    private static function depreciation(object $v, string $from, string $to): float
    {
        $yearly = $v->ownership === 'OWN' ? self::yearlyDepreciation($v->purchase_value, $v->salvage_value, $v->useful_life_years) : null;
        if ($yearly === null) {
            return 0.0;
        }
        $start = max($from, $v->purchase_date ? substr((string) $v->purchase_date, 0, 10) : $from);
        $end = min($to, $v->disposed_on ? substr((string) $v->disposed_on, 0, 10) : $to);
        // Fully written down after its useful years.
        if ($v->purchase_date) {
            $end = min($end, CarbonImmutable::parse($v->purchase_date)->addYears((int) $v->useful_life_years)->toDateString());
        }
        if ($end < $start) {
            return 0.0;
        }
        $days = CarbonImmutable::parse($start)->diffInDays(CarbonImmutable::parse($end)) + 1;

        return round((float) $yearly * $days / 365, 2);
    }

    /** The company's rows of a Transport table (the reports read through the query builder, past the models' tenant scope). */
    private static function q(string $table, ?string $alias = null): Builder
    {
        return DB::table($alias ? "{$table} as {$alias}" : $table)->where(($alias ?? $table).'.company_id', app(TenantContext::class)->companyId());
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} the Dhaka days as UTC bounds */
    private static function utc(string $from, string $to): array
    {
        return [CarbonImmutable::parse($from, TransportTime::TZ)->startOfDay()->utc(), CarbonImmutable::parse($to, TransportTime::TZ)->endOfDay()->utc()];
    }
}
