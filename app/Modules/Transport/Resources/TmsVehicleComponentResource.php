<?php

declare(strict_types=1);

namespace App\Modules\Transport\Resources;

use App\Modules\Transport\Models\TmsVehicleComponent;
use App\Modules\Transport\Support\TransportLists as L;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Tyres & Batteries: what is fitted to each vehicle, when and at what km,
 * when it should be replaced, and when it came off (plan 39/01 §9 #8).
 */
class TmsVehicleComponentResource extends TransportResource
{
    public function key(): string
    {
        return 'transport-components';
    }

    public function model(): string
    {
        return TmsVehicleComponent::class;
    }

    public function columns(): array
    {
        return ['vehicle_id', 'kind', 'serial_no', 'brand', 'position', 'fitted_on', 'fitted_km', 'replace_after_km', 'replace_by', 'removed_on', 'removed_km', 'cost', 'remarks'];
    }

    public function query(): Builder
    {
        return TmsVehicleComponent::query()->orderByRaw('removed_on is not null')->orderByDesc('fitted_on');
    }

    public function rules(?Model $row): array
    {
        $required = $row ? 'sometimes' : 'required';

        return [
            'vehicle_id' => [$required, $this->own('tms_vehicles')],
            'kind' => [$required, Rule::in(L::COMPONENT_KINDS)],
            'serial_no' => ['nullable', 'string', 'max:64'],
            'brand' => ['nullable', 'string', 'max:64'],
            'position' => ['nullable', 'string', 'max:32'],
            'fitted_on' => [$required, 'date'],
            'fitted_km' => ['nullable', 'integer', 'min:0'],
            'replace_after_km' => ['nullable', 'integer', 'min:1'],
            'replace_by' => ['nullable', 'date', 'after_or_equal:fitted_on'],
            'removed_on' => ['nullable', 'date', 'after_or_equal:fitted_on'],
            'removed_km' => ['nullable', 'integer', 'min:0'],
            'cost' => ['nullable', 'numeric', 'min:0'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function present(Model $row): array
    {
        $out = parent::present($row);
        $vehicle = DB::table('tms_vehicles')->where('id', $row->getAttribute('vehicle_id'))->first(['reg_no', 'odometer_km']);
        $out['reg_no'] = $vehicle?->reg_no;
        $out['state'] = $row->getAttribute('removed_on') ? 'REMOVED' : $this->state($row, $vehicle?->odometer_km);

        return $out;
    }

    /** DUE when the replace-by date or km is near (30 days / 1,000 km), OVERDUE past it, else FITTED. */
    private function state(Model $row, ?int $odometer): string
    {
        $by = $row->getAttribute('replace_by');
        if ($by) {
            $days = L::daysLeft($by);
            if ($days < 0) {
                return 'OVERDUE';
            }
            if ($days <= L::DUE_DAYS) {
                return 'DUE';
            }
        }
        $after = $row->getAttribute('replace_after_km');
        if ($after && $odometer !== null) {
            $left = (int) $row->getAttribute('fitted_km') + (int) $after - $odometer;
            if ($left < 0) {
                return 'OVERDUE';
            }
            if ($left <= 1000) {
                return 'DUE';
            }
        }

        return 'FITTED';
    }
}
