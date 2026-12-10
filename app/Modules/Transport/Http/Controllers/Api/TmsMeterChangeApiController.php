<?php

declare(strict_types=1);

namespace App\Modules\Transport\Http\Controllers\Api;

use App\Modules\Transport\Models\TmsMeterChange;
use App\Modules\Transport\Support\TmsMeter;
use App\Modules\Transport\Support\TransportTime;
use App\Shared\Files\Models\FileAttachment;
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
 * Odometer Changes (AnnotechERP 39, plan §9 #7). A replaced meter starts
 * low, and every km check (trip, daily duty, fuel) would refuse its readings.
 * Transport writes the old meter's last reading and the new one's first, with
 * the reason and a photo of the new meter; an approver (`transport.approve`)
 * passes it, and from then on the vehicle reads from the new meter:
 *  - the vehicle's reading becomes the new meter's first;
 *  - service plans and fitted tyres/batteries keep their km to go — their
 *    "last done" / "fitted at" readings move by the same step;
 *  - a fuel fill is compared with the fills after the change (TmsMeter).
 * One change waits per vehicle at a time.
 */
class TmsMeterChangeApiController extends ApiController
{
    public function index(): JsonResponse
    {
        $this->allowEither('transport.manage', 'transport.view', 'transport.approve');
        $rows = TmsMeterChange::query()->orderByRaw("case status when 'PENDING' then 0 else 1 end")->orderByDesc('changed_at')->limit(500)->get();

        return ApiResponse::ok($this->present($rows));
    }

    public function store(Request $request): JsonResponse
    {
        $this->allow('transport.manage');
        $company = app(TenantContext::class)->companyId();
        $d = $request->validate([
            'vehicle_id' => ['required', Rule::exists('tms_vehicles', 'id')->where('company_id', $company)],
            'changed_at' => ['nullable', 'date'],
            'old_end_km' => ['required', 'integer', 'min:0', 'max:9999999'],
            'new_start_km' => ['required', 'integer', 'min:0', 'max:9999999', 'different:old_end_km'],
            'reason' => ['required', 'string', 'max:255'],
            'photo_id' => ['nullable', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($company): void {
                if (! FileAttachment::query()->whereKey($value)->where('attachable_type', TmsPhotoApiController::TYPE)->where('company_id', $company)->exists()) {
                    $fail(__('transport.trip.v.photo_required'));
                }
            }],
        ]);
        $vehicle = DB::table('tms_vehicles')->where('id', $d['vehicle_id'])->first(['odometer_km']);
        if ($vehicle->odometer_km !== null && (int) $d['old_end_km'] < (int) $vehicle->odometer_km) {
            throw ValidationException::withMessages(['old_end_km' => __('transport.meter.v.old_below', ['km' => number_format((int) $vehicle->odometer_km)])]);
        }
        if (TmsMeterChange::query()->where('vehicle_id', $d['vehicle_id'])->where('status', 'PENDING')->exists()) {
            throw ValidationException::withMessages(['vehicle_id' => __('transport.meter.v.pending')]);
        }
        $at = ! empty($d['changed_at']) ? TransportTime::fromLocal($d['changed_at']) : CarbonImmutable::now();
        if ($at->isFuture()) {
            throw ValidationException::withMessages(['changed_at' => __('transport.meter.v.future')]);
        }
        $last = TmsMeter::lastChange($d['vehicle_id']);
        if ($last && $at->lessThanOrEqualTo(CarbonImmutable::parse($last->changed_at, 'UTC'))) {
            throw ValidationException::withMessages(['changed_at' => __('transport.meter.v.before_last')]);
        }
        $row = TmsMeterChange::query()->create([
            'vehicle_id' => $d['vehicle_id'], 'changed_at' => $at, 'old_end_km' => (int) $d['old_end_km'], 'new_start_km' => (int) $d['new_start_km'],
            'reason' => $d['reason'], 'photo_id' => $d['photo_id'] ?? null, 'status' => 'PENDING', 'requested_by' => $this->caller()->auditUserId(),
        ]);

        return ApiResponse::created($this->present(collect([$row]))[0]);
    }

    public function approve(string $change): JsonResponse
    {
        $this->allow('transport.approve');
        $row = $this->pending($change);
        $step = (int) $row->new_start_km - (int) $row->old_end_km;
        DB::transaction(function () use ($row, $step): void {
            $row->update(['status' => 'APPROVED', 'decided_by' => $this->caller()->auditUserId(), 'decided_at' => now()]);
            DB::table('tms_vehicles')->where('id', $row->vehicle_id)->update(['odometer_km' => (int) $row->new_start_km, 'updated_at' => now()]);
            // Km to go stay as they were: the readings they count from move by the same step (never below nought).
            DB::table('tms_service_plans')->where('vehicle_id', $row->vehicle_id)->whereNotNull('last_km')
                ->update(['last_km' => DB::raw('greatest(0, last_km + ('.$step.'))'), 'updated_at' => now()]);
            DB::table('tms_vehicle_components')->where('vehicle_id', $row->vehicle_id)->whereNull('removed_on')->whereNotNull('fitted_km')
                ->update(['fitted_km' => DB::raw('greatest(0, fitted_km + ('.$step.'))'), 'updated_at' => now()]);
        });

        return ApiResponse::ok($this->present(collect([$row->fresh()]))[0]);
    }

    public function reject(Request $request, string $change): JsonResponse
    {
        $this->allow('transport.approve');
        $row = $this->pending($change);
        $d = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $row->update(['status' => 'REJECTED', 'decided_by' => $this->caller()->auditUserId(), 'decided_at' => now(), 'decision_note' => $d['note']]);

        return ApiResponse::ok($this->present(collect([$row->fresh()]))[0]);
    }

    private function pending(string $id): TmsMeterChange
    {
        $row = TmsMeterChange::query()->find($id);
        abort_if($row === null, 404);
        if ($row->status !== 'PENDING') {
            throw ValidationException::withMessages(['status' => __('transport.meter.v.decided')]);
        }

        return $row;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, TmsMeterChange>  $rows
     * @return list<array<string, mixed>>
     */
    private function present($rows): array
    {
        $vehicles = DB::table('tms_vehicles')->whereIn('id', $rows->pluck('vehicle_id'))->get(['id', 'reg_no', 'name', 'odometer_km'])->keyBy('id');
        $users = DB::table('users')->whereIn('id', $rows->pluck('requested_by')->merge($rows->pluck('decided_by'))->filter())->pluck('name', 'id');

        return $rows->map(fn (TmsMeterChange $r) => [
            'id' => $r->id, 'vehicle_id' => $r->vehicle_id, 'reg_no' => $vehicles[$r->vehicle_id]->reg_no ?? null, 'vehicle' => $vehicles[$r->vehicle_id]->name ?? null,
            'changed_at' => TransportTime::field($r->changed_at), 'old_end_km' => $r->old_end_km, 'new_start_km' => $r->new_start_km, 'reason' => $r->reason,
            'photo_id' => $r->photo_id, 'status' => $r->status, 'requested_by' => $users[$r->requested_by] ?? null, 'decided_by' => $users[$r->decided_by] ?? null,
            'decided_at' => TransportTime::field($r->decided_at), 'decision_note' => $r->decision_note,
        ])->values()->all();
    }
}
