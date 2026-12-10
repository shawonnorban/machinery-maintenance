<?php

declare(strict_types=1);

namespace App\Modules\Transport\Resources;

use App\Modules\Transport\Models\TmsServicePlan;
use App\Modules\Transport\Support\TransportLists as L;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Service Plans (AnnotechERP 39, step 3; plan §4): a service every so many km
 * or days — engine oil every 5,000 km, brakes every 6 months — and when it was
 * last done. Due when within 500 km or 15 days, overdue past it; closing a
 * maintenance job made for the plan moves "last done" on.
 */
class TmsServicePlanResource extends TransportResource
{
    public function key(): string
    {
        return 'transport-service-plans';
    }

    public function model(): string
    {
        return TmsServicePlan::class;
    }

    public function columns(): array
    {
        return ['vehicle_id', 'name', 'every_km', 'every_days', 'last_km', 'last_on', 'remarks', 'active'];
    }

    public function booleans(): array
    {
        return ['active'];
    }

    public function defaults(): array
    {
        return ['active' => true];
    }

    public function query(): Builder
    {
        return TmsServicePlan::query()->orderByDesc('active')->orderBy('name');
    }

    public function rules(?Model $row): array
    {
        $required = $row ? 'sometimes' : 'required';

        return [
            'vehicle_id' => [$required, $this->own('tms_vehicles')],
            'name' => [$required, 'string', 'max:255'],
            'every_km' => ['nullable', 'integer', 'min:1'],
            'every_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'last_km' => ['nullable', 'integer', 'min:0'],
            'last_on' => ['nullable', 'date'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    public function beforeSave(array $data, ?Model $row): array
    {
        $km = array_key_exists('every_km', $data) ? $data['every_km'] : $row?->getAttribute('every_km');
        $days = array_key_exists('every_days', $data) ? $data['every_days'] : $row?->getAttribute('every_days');
        if (! $km && ! $days) {
            throw ValidationException::withMessages(['every_km' => __('transport.plan.v.every')]);
        }

        return $data;
    }

    public function present(Model $row): array
    {
        $out = parent::present($row);
        $vehicle = DB::table('tms_vehicles')->where('id', $row->getAttribute('vehicle_id'))->first(['reg_no', 'name', 'odometer_km']);
        $out['reg_no'] = $vehicle?->reg_no;
        $out['vehicle'] = $vehicle?->name;
        $out['odometer_km'] = $vehicle?->odometer_km;
        [$out['next_km'], $out['next_on'], $out['state']] = self::due($row, $vehicle?->odometer_km);

        return $out;
    }

    /** @return array{0: ?int, 1: ?string, 2: string} the next km, the next date and DUE / OVERDUE / OK */
    public static function due(Model $plan, ?int $odometer): array
    {
        $nextKm = $plan->getAttribute('every_km') && $plan->getAttribute('last_km') !== null ? (int) $plan->getAttribute('last_km') + (int) $plan->getAttribute('every_km') : null;
        $last = $plan->getAttribute('last_on');
        $nextOn = $plan->getAttribute('every_days') && $last ? CarbonImmutable::parse($last)->addDays((int) $plan->getAttribute('every_days'))->toDateString() : null;
        $state = 'OK';
        if ($nextKm !== null && $odometer !== null) {
            $state = $odometer > $nextKm ? 'OVERDUE' : ($nextKm - $odometer <= 500 ? 'DUE' : $state);
        }
        if ($nextOn !== null && $state !== 'OVERDUE') {
            $days = L::daysLeft(CarbonImmutable::parse($nextOn));
            $state = $days < 0 ? 'OVERDUE' : ($days <= 15 ? 'DUE' : $state);
        }

        return [$nextKm, $nextOn, $plan->getAttribute('active') ? $state : 'INACTIVE'];
    }
}
