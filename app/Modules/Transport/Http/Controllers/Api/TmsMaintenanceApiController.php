<?php

declare(strict_types=1);

namespace App\Modules\Transport\Http\Controllers\Api;

use App\Modules\Transport\Models\TmsMaintenanceBill;
use App\Modules\Transport\Models\TmsMaintenanceBillLine;
use App\Modules\Transport\Models\TmsServicePlan;
use App\Modules\Transport\Support\TmsMeter;
use App\Modules\Transport\Support\TransportLedger;
use App\Modules\Transport\Support\TransportNotices;
use App\Modules\Transport\Support\TransportDriverApp;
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
 * Maintenance (AnnotechERP 39, step 3; plan §10.4). A job is opened —
 * preventive (for a service plan), a breakdown, or other — with the problem
 * and the odometer, and the vehicle leaves service at once (the source never
 * did, §3 #5): no trip can be given it. It is closed with the workshop's bill
 * and its lines; the vehicle comes back when it has no other open job, and a
 * plan's "last done" moves on. Closed jobs are the Maintenance Bills, next to
 * the bills brought over from norbangroup-erp. Numbered MT-2612-0001.
 */
class TmsMaintenanceApiController extends ApiController
{
    public const KINDS = ['PREVENTIVE', 'BREAKDOWN', 'OTHER'];

    public function index(Request $request): JsonResponse
    {
        $this->allowEither('transport.manage', 'transport.view');
        $f = $request->validate(['status' => ['nullable', Rule::in(['OPEN', 'CLOSED'])]]);
        $rows = TmsMaintenanceBill::query()->where('source', 'MANUAL')
            ->when(NoticeRows::of($request), fn ($q, $ids) => $q->whereIn('id', $ids)) // a notification's own record (?notice=)
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByRaw("case status when 'OPEN' then 0 else 1 end")->orderByDesc('opened_at')->limit(1000)->get();

        return ApiResponse::ok($this->present($rows));
    }

    public function show(string $job): JsonResponse
    {
        $this->allowEither('transport.manage', 'transport.view');
        $row = $this->find($job);
        $out = $this->present(collect([$row]))[0];
        $out['lines'] = TmsMaintenanceBillLine::query()->where('bill_id', $row->id)->orderBy('line_no')->get(['line_no', 'item_name', 'quantity', 'unit', 'amount'])->toArray();

        return ApiResponse::ok($out);
    }

    public function open(Request $request): JsonResponse
    {
        $this->allowEither('transport.manage', 'transport.trip');
        $company = app(TenantContext::class)->companyId();
        $d = $request->validate([
            'vehicle_id' => ['required', Rule::exists('tms_vehicles', 'id')->where('company_id', $company)],
            'kind' => ['required', Rule::in(self::KINDS)],
            'service_plan_id' => ['nullable', Rule::exists('tms_service_plans', 'id')->where('company_id', $company)],
            'problem' => ['required', 'string', 'max:2000'],
            'odometer_km' => ['nullable', 'integer', 'min:0'],
            'opened_at' => ['nullable', 'date'],
            'photo_id' => ['nullable', 'string', fn (string $a, mixed $v, \Closure $fail) => \App\Shared\Files\Models\FileAttachment::query()->whereKey($v)->where('company_id', $company)->exists() ?: $fail(__('transport.trip.v.photo_required'))],
            'client_ref' => ['nullable', 'string', 'max:64'],
        ]);
        // A breakdown sent again from the driver's phone (its answer lost): taken once.
        if (! empty($d['client_ref']) && ($same = TmsMaintenanceBill::query()->where('client_ref', $d['client_ref'])->first())) {
            return ApiResponse::created($this->present(collect([$same]))[0]);
        }
        $driver = ! $this->caller()->can('transport.manage');
        if ($driver) {
            // A driver reports only for the vehicle he drives: his own, or one of his trips today.
            $mine = TransportDriverApp::driverIds($this->caller()->auditUserId(), $company);
            $his = DB::table('tms_vehicles')->where('id', $d['vehicle_id'])->whereIn('driver_id', $mine)->exists()
                || DB::table('tms_trips')->where('vehicle_id', $d['vehicle_id'])->whereIn('driver_id', $mine)->whereIn('status', ['SCHEDULED', 'STARTED'])->exists();
            abort_unless($his, 403);
        }
        $vehicle = DB::table('tms_vehicles')->where('id', $d['vehicle_id'])->first(['status', 'reg_no']);
        if (in_array($vehicle->status, ['INACTIVE', 'DISPOSED'], true)) {
            throw ValidationException::withMessages(['vehicle_id' => __('transport.trip.v.vehicle_status', ['status' => __('transport.opt.vehicle_status.'.$vehicle->status)])]);
        }
        $row = DB::transaction(function () use ($d): TmsMaintenanceBill {
            $row = TmsMaintenanceBill::query()->create([
                'vehicle_id' => $d['vehicle_id'], 'job_no' => TransportTime::next(TmsMaintenanceBill::class, 'job_no', 'MT'), 'kind' => $d['kind'], 'status' => 'OPEN',
                'service_plan_id' => $d['service_plan_id'] ?? null, 'problem' => $d['problem'], 'odometer_km' => $d['odometer_km'] ?? null,
                'opened_at' => ! empty($d['opened_at']) ? TransportTime::fromLocal($d['opened_at']) : now(), 'opened_by' => $this->caller()->auditUserId(),
                'source' => 'MANUAL', 'paid_by' => 'COMPANY', 'total_amount' => 0, 'photo_id' => $d['photo_id'] ?? null, 'client_ref' => $d['client_ref'] ?? null,
            ]);
            // Out of service until the job is closed.
            DB::table('tms_vehicles')->where('id', $d['vehicle_id'])->update(['status' => 'MAINTENANCE', 'updated_at' => now()]);

            return $row;
        });

        if ($driver || $d['kind'] === 'BREAKDOWN') {
            TransportNotices::breakdown($row, (string) $vehicle->reg_no, $this->caller()->auditUserId());
        }

        return ApiResponse::created($this->present(collect([$row]))[0]);
    }

    public function close(Request $request, string $job): JsonResponse
    {
        $this->allow('transport.manage');
        $row = $this->find($job);
        $d = $request->validate([
            'bill_no' => ['required', 'string', 'max:64'],
            'bill_date' => ['required', 'date'],
            // Picked from the Workshops list, never typed (user, 2026-12-02).
            'workshop_id' => ['required', Rule::exists('tms_workshops', 'id')->where('company_id', app(TenantContext::class)->companyId())],
            'paid_by' => ['nullable', Rule::in(['COMPANY', 'DRIVER', 'VENDOR'])],
            'odometer_km' => ['nullable', 'integer', 'min:0'],
            'closed_at' => ['nullable', 'date'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.item_name' => ['required', 'string', 'max:255'],
            'lines.*.quantity' => ['nullable', 'numeric', 'min:0'],
            'lines.*.unit' => ['nullable', 'string', 'max:16'],
            'lines.*.amount' => ['required', 'numeric', 'min:0'],
        ]);
        if ($row->status !== 'OPEN') {
            throw ValidationException::withMessages(['status' => __('transport.mt.v.closed')]);
        }
        $lines = array_values($d['lines']);
        $workshop = DB::table('tms_workshops')->where('id', $d['workshop_id'])->value('name');
        DB::transaction(function () use ($row, $d, $lines, $workshop): void {
            foreach ($lines as $i => $line) {
                TmsMaintenanceBillLine::query()->create(['bill_id' => $row->id, 'line_no' => $i + 1, 'item_name' => $line['item_name'], 'quantity' => $line['quantity'] ?? null,
                    'unit' => $line['unit'] ?? null, 'amount' => $line['amount']]);
            }
            $closedAt = ! empty($d['closed_at']) ? TransportTime::fromLocal($d['closed_at']) : now();
            $row->update(['status' => 'CLOSED', 'bill_no' => $d['bill_no'], 'bill_date' => $d['bill_date'], 'workshop_id' => $d['workshop_id'], 'workshop_name' => $workshop,
                'paid_by' => $d['paid_by'] ?? 'COMPANY', 'odometer_km' => $d['odometer_km'] ?? $row->odometer_km, 'closed_at' => $closedAt, 'closed_by' => $this->caller()->auditUserId(),
                'month_of' => \Carbon\CarbonImmutable::parse($d['bill_date'])->format('F-Y'), 'total_amount' => round(array_sum(array_map(fn ($l) => (float) $l['amount'], $lines)), 2),
                'remarks' => $d['remarks'] ?? $row->remarks]);
            // Back in service when no other job is open on it.
            if (! TmsMaintenanceBill::query()->where('vehicle_id', $row->vehicle_id)->where('status', 'OPEN')->exists()) {
                DB::table('tms_vehicles')->where('id', $row->vehicle_id)->where('status', 'MAINTENANCE')->update(['status' => 'AVAILABLE', 'updated_at' => now()]);
            }
            $km = $d['odometer_km'] ?? $row->odometer_km;
            if ($row->service_plan_id) {
                TmsServicePlan::query()->whereKey($row->service_plan_id)->update(['last_on' => TransportTime::local($closedAt)->toDateString()] + ($km !== null ? ['last_km' => (int) $km] : []));
            }
            if ($km !== null) {
                TmsMeter::bump($row->vehicle_id, (int) $km, $row->opened_at);
            }
        });
        TransportLedger::maintenance($row->fresh());

        return $this->show($row->job_no);
    }

    private function find(string $no): TmsMaintenanceBill
    {
        $row = TmsMaintenanceBill::query()->where('job_no', $no)->first();
        abort_if($row === null, 404);

        return $row;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, TmsMaintenanceBill>  $rows
     * @return list<array<string, mixed>>
     */
    private function present($rows): array
    {
        $vehicles = DB::table('tms_vehicles')->whereIn('id', $rows->pluck('vehicle_id'))->get(['id', 'reg_no', 'name'])->keyBy('id');
        $plans = DB::table('tms_service_plans')->whereIn('id', $rows->pluck('service_plan_id')->filter())->pluck('name', 'id');

        return $rows->map(fn (TmsMaintenanceBill $r) => [
            'id' => $r->id, 'job_no' => $r->job_no, 'status' => $r->status, 'kind' => $r->kind, 'problem' => $r->problem,
            'vehicle_id' => $r->vehicle_id, 'reg_no' => $vehicles[$r->vehicle_id]->reg_no ?? null, 'vehicle' => $vehicles[$r->vehicle_id]->name ?? null,
            'service_plan' => $r->service_plan_id ? ($plans[$r->service_plan_id] ?? null) : null, 'odometer_km' => $r->odometer_km,
            'opened_at' => TransportTime::field($r->opened_at), 'closed_at' => TransportTime::field($r->closed_at),
            'days_out' => $r->opened_at ? (int) $r->opened_at->diffInDays($r->closed_at ?? now()) : null,
            'bill_no' => $r->bill_no, 'bill_date' => $r->bill_date?->format('Y-m-d'), 'workshop_name' => $r->workshop_name, 'paid_by' => $r->paid_by,
            'total_amount' => $r->total_amount, 'remarks' => $r->remarks,
        ])->all();
    }
}
