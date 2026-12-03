<?php

declare(strict_types=1);

namespace App\Modules\Transport\Resources;

use App\Modules\Transport\Models\TmsVehicle;
use App\Modules\Transport\Support\TransportLists as L;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Vehicles: the fleet, own and rented (plan 39/01 §7.1). The registration
 * number is the vehicle's readable reference and unique within the company;
 * who pays a traffic fine is fixed here (user, 2026-12-02); a vehicle is
 * never deleted — it is marked Inactive or Disposed.
 */
class TmsVehicleResource extends TransportResource
{
    public function key(): string
    {
        return 'transport-vehicles';
    }

    public function model(): string
    {
        return TmsVehicle::class;
    }

    public function columns(): array
    {
        return ['reg_no', 'name', 'category', 'ownership', 'vendor_id', 'driver_id', 'factory_id', 'unit_label', 'seats', 'model_year', 'purchase_date', 'registration_date',
            'engine_cc', 'fuel_type', 'purchase_value', 'useful_life_years', 'salvage_value', 'licence_class', 'fine_payer', 'assigned_employee_id', 'odometer_km', 'km_per_litre_norm', 'status', 'remarks',
            'disposed_on', 'disposal_kind', 'disposal_value', 'disposal_note'];
    }

    public function defaults(): array
    {
        return ['ownership' => 'OWN', 'status' => 'AVAILABLE', 'fine_payer' => 'COMPANY'];
    }

    public function query(): Builder
    {
        return TmsVehicle::query()->orderBy('reg_no');
    }

    public function rules(?Model $row): array
    {
        $required = $row ? 'sometimes' : 'required';

        return [
            'reg_no' => [$required, 'string', 'max:32', $this->uniqueIn('reg_no', $row, 'transport.v.reg_taken', fn (string $v): string => L::regNo($v))],
            'name' => [$required, 'string', 'max:255'],
            'category' => [$required, Rule::in(L::CATEGORIES)],
            'ownership' => ['sometimes', Rule::in(L::OWNERSHIP)],
            'vendor_id' => ['nullable', $this->own('tms_vendors')],
            'driver_id' => ['nullable', $this->own('tms_drivers')],
            'factory_id' => ['nullable', $this->own('factories')],
            'seats' => ['nullable', 'integer', 'min:1', 'max:200'],
            'model_year' => ['nullable', 'integer', 'min:1950', 'max:2100'],
            'purchase_date' => ['nullable', 'date'],
            'registration_date' => ['nullable', 'date'],
            'engine_cc' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'fuel_type' => ['nullable', Rule::in(L::FUELS)],
            'purchase_value' => ['nullable', 'numeric', 'min:0'],
            'useful_life_years' => ['nullable', 'integer', 'min:1', 'max:50'],
            'salvage_value' => ['nullable', 'numeric', 'min:0'],
            'disposed_on' => ['nullable', 'date', 'before_or_equal:today'],
            'disposal_kind' => ['nullable', Rule::in(['SOLD', 'SCRAPPED'])],
            'disposal_value' => ['nullable', 'numeric', 'min:0'],
            'disposal_note' => ['nullable', 'string', 'max:2000'],
            'licence_class' => ['nullable', Rule::in(L::LICENCE_CLASSES)],
            'fine_payer' => ['sometimes', Rule::in(L::FINE_PAYERS)],
            'assigned_employee_id' => ['nullable', $this->own('hr_employees')],
            'odometer_km' => ['nullable', 'integer', 'min:0'],
            'km_per_litre_norm' => ['nullable', 'numeric', 'min:0', 'max:999'],
            'status' => ['sometimes', Rule::in(L::VEHICLE_STATUSES)],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function beforeSave(array $data, ?Model $row): array
    {
        if (isset($data['reg_no'])) {
            $data['reg_no'] = L::regNo((string) $data['reg_no']);
        }
        $ownership = $data['ownership'] ?? $row?->getAttribute('ownership') ?? 'OWN';
        $vendor = array_key_exists('vendor_id', $data) ? $data['vendor_id'] : $row?->getAttribute('vendor_id');
        $payer = $data['fine_payer'] ?? $row?->getAttribute('fine_payer') ?? 'COMPANY';
        if ($ownership === 'RENTAL' && ! $vendor) {
            throw ValidationException::withMessages(['vendor_id' => __('transport.v.vendor_required')]);
        }
        if ($ownership === 'OWN') {
            $data['vendor_id'] = null;
            if ($payer === 'VENDOR') {
                throw ValidationException::withMessages(['fine_payer' => __('transport.v.vendor_fine_own')]);
            }
        }
        // A vehicle of a category asks a licence of its class unless one is chosen.
        if (! $row && empty($data['licence_class'])) {
            $data['licence_class'] = L::CATEGORY_LICENCE[$data['category'] ?? 'OTHER'] ?? 'LIGHT';
        }
        if (array_key_exists('licence_class', $data) && $data['licence_class'] === null) {
            unset($data['licence_class']);
        }
        // Sold or scrapped: the day and how are needed; the vehicle can no longer be picked (step 5).
        $status = $data['status'] ?? $row?->getAttribute('status');
        if ($status === 'DISPOSED') {
            foreach (['disposed_on', 'disposal_kind'] as $field) {
                if (empty($data[$field] ?? $row?->getAttribute($field))) {
                    throw ValidationException::withMessages([$field => __('transport.v.disposal_needed')]);
                }
            }
            $data['driver_id'] = null;
        } elseif (array_key_exists('status', $data)) {
            $data += ['disposed_on' => null, 'disposal_kind' => null, 'disposal_value' => null];
        }
        $value = (float) ($data['purchase_value'] ?? $row?->getAttribute('purchase_value') ?? 0);
        $salvage = $data['salvage_value'] ?? $row?->getAttribute('salvage_value');
        if ($salvage !== null && (float) $salvage > $value && $value > 0) {
            throw ValidationException::withMessages(['salvage_value' => __('transport.v.salvage_over')]);
        }
        // A factory chosen replaces the source's unrecognised unit word.
        if (! empty($data['factory_id'])) {
            $data['unit_label'] = null;
        }

        return $data;
    }

    public function present(Model $row): array
    {
        $out = parent::present($row);
        $out['purchase_value'] = $row->getAttribute('purchase_value');
        $out['factory'] = $row->getAttribute('factory_id')
            ? DB::table('factories')->where('id', $row->getAttribute('factory_id'))->value('code')
            : $row->getAttribute('unit_label');
        // The vehicle's own driver goes with it (user, 2026-12-02).
        $out['driver'] = $row->getAttribute('driver_id') ? DB::table('tms_drivers')->where('id', $row->getAttribute('driver_id'))->value('name') : null;
        $out['vendor'] = $row->getAttribute('vendor_id') ? DB::table('tms_vendors')->where('id', $row->getAttribute('vendor_id'))->value('name') : null;
        $employee = $row->getAttribute('assigned_employee_id')
            ? DB::table('hr_employees')->where('id', $row->getAttribute('assigned_employee_id'))->first(['employee_code', 'name'])
            : null;
        $out['assigned_to'] = $employee ? trim($employee->name.' ('.$employee->employee_code.')') : null;
        $out['drivers'] = DB::table('tms_driver_vehicles')->join('tms_drivers', 'tms_drivers.id', '=', 'tms_driver_vehicles.driver_id')
            ->where('tms_driver_vehicles.vehicle_id', $row->getKey())->orderBy('tms_drivers.name')->pluck('tms_drivers.name')->all();

        // The paper due soonest decides the vehicle's paper state.
        $next = DB::table('tms_vehicle_papers')->where('vehicle_id', $row->getKey())->where('is_current', true)
            ->whereNotNull('expiry_date')->orderBy('expiry_date')->first(['paper_type', 'expiry_date']);
        $out['next_paper'] = $next?->paper_type;
        $out['next_expiry'] = $next?->expiry_date;
        $out['papers_state'] = $next ? L::dueState(new \DateTimeImmutable((string) $next->expiry_date)) : null;
        $out['bills'] = DB::table('tms_maintenance_bills')->where('vehicle_id', $row->getKey())->count();
        // Straight line over its useful years, down to what it is worth at the end (step 5).
        $out['depreciation_year'] = \App\Modules\Transport\Support\TransportCosts::yearlyDepreciation($row->getAttribute('purchase_value'), $row->getAttribute('salvage_value'), $row->getAttribute('useful_life_years'));
        foreach (['salvage_value', 'disposal_value'] as $n) {
            $out[$n] = $row->getAttribute($n);
        }

        return $out;
    }
}
