<?php

declare(strict_types=1);

namespace App\Modules\Transport\Http\Controllers\Api;

use App\Shared\Http\Api\ApiController;
use App\Shared\Http\Api\ApiResponse;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Maintenance Bills (AnnotechERP 39): the workshop bills brought over from
 * norbangroup-erp, read only — new maintenance comes with step 4.
 *
 * Management reads them by vehicle (user, 2026-12-02): `summary` groups the
 * bills by registration number, by vehicle (its name / model — every
 * "HIACE (Microbus)" together) or by workshop, with the bills, vehicles,
 * workshops, amount and the first and last bill date of each; `index` lists
 * the single bills of whatever a group or the filters narrow it to; `show`
 * opens one bill with its lines. Every list takes the same filters: a
 * registration no, a vehicle name, a workshop, a date range and a search
 * over bill no, workshop and item.
 */
class TmsMaintenanceBillApiController extends ApiController
{
    private const LIMIT = 1000;

    /** group => [the column it groups by, the column it shows]. */
    private const GROUPS = [
        'reg_no' => ['v.reg_no', 'v.reg_no'],
        'vehicle' => ['v.name', 'v.name'],
        'workshop' => ["coalesce(nullif(trim(b.workshop_name), ''), '—')", "coalesce(nullif(trim(b.workshop_name), ''), '—')"],
    ];

    public function index(Request $request): JsonResponse
    {
        $this->allow('transport.view');
        $query = $this->filtered($request);

        $summary = (clone $query)->selectRaw('count(*) as bills, coalesce(sum(b.total_amount), 0) as amount, count(distinct b.vehicle_id) as vehicles')->first();
        $rows = $query->orderByDesc('b.bill_date')->orderBy('v.reg_no')->limit(self::LIMIT)
            ->get(['b.id', 'b.bill_no', 'b.bill_date', 'b.month_of', 'b.workshop_name', 'b.paid_by', 'b.total_amount', 'b.source', 'v.reg_no', 'v.name as vehicle'])
            ->map(fn ($r): array => (array) $r + ['lines' => 0])->all();
        $counts = DB::table('tms_maintenance_bill_lines')->whereIn('bill_id', array_column($rows, 'id'))
            ->groupBy('bill_id')->selectRaw('bill_id, count(*) as n')->pluck('n', 'bill_id');
        foreach ($rows as &$row) {
            $row['lines'] = (int) ($counts[$row['id']] ?? 0);
        }
        unset($row);

        return ApiResponse::ok([
            'rows' => $rows,
            'summary' => ['bills' => (int) $summary->bills, 'amount' => (string) $summary->amount, 'vehicles' => (int) $summary->vehicles],
            'limited' => (int) $summary->bills > self::LIMIT,
        ]);
    }

    /** The bills grouped by registration no, vehicle (name) or workshop. */
    public function summary(Request $request): JsonResponse
    {
        $this->allow('transport.view');
        $by = $request->validate(['by' => ['required', Rule::in(array_keys(self::GROUPS))]])['by'];
        [$group, $label] = self::GROUPS[$by];
        $query = $this->filtered($request);

        $total = (clone $query)->selectRaw('count(*) as bills, coalesce(sum(b.total_amount), 0) as amount, count(distinct b.vehicle_id) as vehicles')->first();
        $rows = $query->groupByRaw($group)
            ->selectRaw("{$label} as \"key\", count(*) as bills, count(distinct b.vehicle_id) as vehicles, count(distinct coalesce(nullif(trim(b.workshop_name), ''), '—')) as workshops,
                coalesce(sum(b.total_amount), 0) as amount, min(b.bill_date) as first_date, max(b.bill_date) as last_date,
                string_agg(distinct v.reg_no, ', ') as reg_nos, string_agg(distinct v.name, ', ') as names")
            ->orderByRaw('sum(b.total_amount) desc')->get()
            ->map(fn ($r): array => [
                'key' => (string) $r->key, 'bills' => (int) $r->bills, 'vehicles' => (int) $r->vehicles, 'workshops' => (int) $r->workshops,
                'amount' => (string) $r->amount, 'average' => $r->bills ? (string) round((float) $r->amount / (int) $r->bills, 2) : '0',
                'first_date' => $r->first_date, 'last_date' => $r->last_date,
                // What sits under the group: a vehicle's name for a registration, the registrations of a model or a workshop.
                'detail' => $by === 'reg_no' ? $r->names : $r->reg_nos,
            ])->all();

        return ApiResponse::ok([
            'by' => $by,
            'rows' => $rows,
            'summary' => ['bills' => (int) $total->bills, 'amount' => (string) $total->amount, 'vehicles' => (int) $total->vehicles, 'groups' => count($rows)],
        ]);
    }

    public function show(string $bill): JsonResponse
    {
        $this->allow('transport.view');
        $company = app(TenantContext::class)->companyId();
        $row = DB::table('tms_maintenance_bills as b')->join('tms_vehicles as v', 'v.id', '=', 'b.vehicle_id')
            ->where('b.company_id', $company)->where('b.id', $bill)
            ->first(['b.id', 'b.bill_no', 'b.bill_date', 'b.month_of', 'b.workshop_name', 'b.paid_by', 'b.total_amount', 'b.source', 'b.remarks', 'v.reg_no', 'v.name as vehicle']);
        abort_if($row === null, 404);
        $lines = DB::table('tms_maintenance_bill_lines')->where('bill_id', $bill)->orderBy('line_no')
            ->get(['line_no', 'item_name', 'quantity', 'unit', 'amount'])->map(fn ($l): array => (array) $l)->all();

        return ApiResponse::ok((array) $row + ['lines' => $lines]);
    }

    /** The company's bills joined to their vehicle, narrowed by the filters every list shares. */
    private function filtered(Request $request): Builder
    {
        $filters = $request->validate([
            'vehicle' => ['nullable', 'string', 'max:32'],
            'vehicle_name' => ['nullable', 'string', 'max:255'],
            'workshop' => ['nullable', 'string', 'max:255'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $like = fn (string $text): string => '%'.str_replace(['%', '_'], ['\%', '\_'], $text).'%';

        return DB::table('tms_maintenance_bills as b')
            ->join('tms_vehicles as v', 'v.id', '=', 'b.vehicle_id')
            ->where('b.company_id', app(TenantContext::class)->companyId())
            // A job still open has no bill yet.
            ->where('b.status', 'CLOSED')
            ->when($filters['vehicle'] ?? null, fn ($q, $reg) => $q->where('v.reg_no', $reg))
            ->when($filters['vehicle_name'] ?? null, fn ($q, $name) => $q->where('v.name', $name))
            ->when($filters['workshop'] ?? null, fn ($q, $w) => $w === '—'
                ? $q->where(fn ($e) => $e->whereNull('b.workshop_name')->orWhereRaw("trim(b.workshop_name) = ''"))
                : $q->whereRaw('trim(b.workshop_name) = ?', [$w]))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->whereDate('b.bill_date', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->whereDate('b.bill_date', '<=', $d))
            ->when($filters['q'] ?? null, function ($q, $text) use ($like): void {
                $q->where(fn ($w) => $w->where('b.bill_no', 'ilike', $like($text))->orWhere('b.workshop_name', 'ilike', $like($text))
                    ->orWhereExists(fn ($e) => $e->from('tms_maintenance_bill_lines as l')->whereColumn('l.bill_id', 'b.id')->where('l.item_name', 'ilike', $like($text))));
            });
    }
}
