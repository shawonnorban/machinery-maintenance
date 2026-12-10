<?php

declare(strict_types=1);

namespace App\Modules\Transport\Resources;

use App\Modules\Transport\Models\TmsDriver;
use App\Modules\Transport\Models\TmsDriverVehicle;
use App\Modules\Transport\Support\TransportLists as L;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Drivers, company and rental (plan 39/01 §7.1). A company driver is an HR
 * employee: the code is the employee code, name and phone come from HR when
 * left blank. A rental driver belongs to a rental vendor and gets the next
 * RD-0001 code — the login the mobile app will use (step 5). `vehicle_ids`
 * ("id,id") are the vehicles the driver usually drives.
 */
class TmsDriverResource extends TransportResource
{
    /** @var list<string>|null the vehicles picked on this save, kept for afterSave */
    private ?array $vehicles = null;

    public function key(): string
    {
        return 'transport-drivers';
    }

    public function model(): string
    {
        return TmsDriver::class;
    }

    public function columns(): array
    {
        return ['driver_type', 'employee_id', 'vendor_id', 'driver_code', 'name', 'phone', 'nid', 'licence_no', 'licence_class', 'licence_expiry', 'photo_id', 'licence_photo_id', 'holiday_pay', 'holiday_mode', 'holiday_rate', 'ot_mode', 'ot_rate', 'remarks', 'active'];
    }

    public function booleans(): array
    {
        return ['active', 'holiday_pay'];
    }

    public function defaults(): array
    {
        return ['active' => true];
    }

    public function query(): Builder
    {
        return TmsDriver::query()->orderBy('driver_type')->orderBy('name');
    }

    public function rules(?Model $row): array
    {
        return [
            'driver_type' => [$row ? 'sometimes' : 'required', Rule::in(L::DRIVER_TYPES)],
            'employee_id' => ['nullable', $this->own('hr_employees')],
            'vendor_id' => ['nullable', $this->own('tms_vendors')],
            'name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'nid' => ['nullable', 'string', 'max:32'],
            'licence_no' => ['nullable', 'string', 'max:64'],
            'licence_class' => ['nullable', Rule::in(L::LICENCE_CLASSES)],
            'licence_expiry' => ['nullable', 'date'],
            'vehicle_ids' => ['nullable', 'string', 'max:4000'],
            // Holiday pay goes to some drivers, not all (user, 2026-12-02).
            'holiday_pay' => ['sometimes', 'boolean'],
            // His photo and his licence's (user, 2026-12-02): stored transport photos of this company.
            'photo_id' => ['nullable', 'string', $this->photo()],
            'licence_photo_id' => ['nullable', 'string', $this->photo()],
            // His own way and rate; left blank, the setting's for his type (user, 2026-12-02).
            'holiday_mode' => ['nullable', Rule::in(['FIXED', 'HOURLY', 'KM'])],
            'holiday_rate' => ['nullable', 'numeric', 'min:0', 'required_with:holiday_mode'],
            'ot_mode' => ['nullable', Rule::in(['NONE', 'FIXED', 'HOURLY', 'KM'])],
            'ot_rate' => ['nullable', 'numeric', 'min:0', 'required_if:ot_mode,FIXED,HOURLY,KM'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    public function beforeSave(array $data, ?Model $row): array
    {
        $this->vehicles = null;
        if (array_key_exists('vehicle_ids', $data)) {
            $ids = array_values(array_filter(explode(',', (string) $data['vehicle_ids'])));
            $known = DB::table('tms_vehicles')->where('company_id', $this->company())->whereIn('id', $ids)->pluck('id')->all();
            $this->vehicles = array_values(array_intersect($ids, $known));
            unset($data['vehicle_ids']);
        }
        // A driver's type does not change after the fact — a new driver is added instead.
        $type = $row?->getAttribute('driver_type') ?? ($data['driver_type'] ?? null);
        unset($data['driver_type']);
        if (! $row) {
            $data['driver_type'] = $type;
        }

        if ($type === 'COMPANY') {
            $employeeId = $data['employee_id'] ?? $row?->getAttribute('employee_id');
            if (! $employeeId) {
                throw ValidationException::withMessages(['employee_id' => __('transport.v.employee_required')]);
            }
            $employee = DB::table('hr_employees')->where('id', $employeeId)->first(['employee_code', 'name', 'mobile', 'nid', 'driving_license_no', 'driving_license_expire']);
            $taken = TmsDriver::query()->where('employee_id', $employeeId)->when($row, fn ($q) => $q->whereKeyNot($row->getKey()))->exists();
            if ($taken) {
                throw ValidationException::withMessages(['employee_id' => __('transport.v.employee_taken')]);
            }
            $data['vendor_id'] = null;
            $data['driver_code'] = (string) $employee->employee_code;
            // Blank fields take what HR already knows.
            foreach (['name' => 'name', 'phone' => 'mobile', 'nid' => 'nid', 'licence_no' => 'driving_license_no', 'licence_expiry' => 'driving_license_expire'] as $own => $hr) {
                if (empty($data[$own]) && empty($row?->getAttribute($own))) {
                    $data[$own] = $employee->{$hr} ?: null;
                }
            }
        } else {
            $vendor = array_key_exists('vendor_id', $data) ? $data['vendor_id'] : $row?->getAttribute('vendor_id');
            if (! $vendor) {
                throw ValidationException::withMessages(['vendor_id' => __('transport.v.vendor_required')]);
            }
            $name = array_key_exists('name', $data) ? $data['name'] : $row?->getAttribute('name');
            if (! filled($name)) {
                throw ValidationException::withMessages(['name' => __('transport.v.name_required')]);
            }
            $data['employee_id'] = null;
            if (! $row) {
                $data['driver_code'] = $this->nextNumber('driver_code', 'RD-');
            }
        }

        return $data;
    }

    public function afterSave(Model $row, bool $created): void
    {
        if ($this->vehicles === null) {
            return;
        }
        TmsDriverVehicle::query()->where('driver_id', $row->getKey())->whereNotIn('vehicle_id', $this->vehicles)->delete();
        $have = TmsDriverVehicle::query()->where('driver_id', $row->getKey())->pluck('vehicle_id')->all();
        foreach (array_diff($this->vehicles, $have) as $vehicleId) {
            TmsDriverVehicle::query()->create(['company_id' => $row->getAttribute('company_id'), 'driver_id' => $row->getKey(), 'vehicle_id' => $vehicleId]);
        }
    }

    /** A stored photo of this company (uploaded through /transport/photos). */
    private function photo(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (! \App\Shared\Files\Models\FileAttachment::query()->whereKey($value)->where('company_id', $this->company())->exists()) {
                $fail(__('transport.trip.v.photo_required'));
            }
        };
    }

    public function present(Model $row): array
    {
        $out = parent::present($row);
        $out['vendor'] = $row->getAttribute('vendor_id') ? DB::table('tms_vendors')->where('id', $row->getAttribute('vendor_id'))->value('name') : null;
        $vehicles = DB::table('tms_driver_vehicles')->join('tms_vehicles', 'tms_vehicles.id', '=', 'tms_driver_vehicles.vehicle_id')
            ->where('tms_driver_vehicles.driver_id', $row->getKey())->orderBy('tms_vehicles.reg_no')->get(['tms_vehicles.id', 'tms_vehicles.reg_no']);
        $out['vehicle_ids'] = $vehicles->pluck('id')->implode(',');
        $out['vehicles'] = $vehicles->pluck('reg_no')->all();
        $expiry = $row->getAttribute('licence_expiry');
        $out['licence_state'] = L::dueState($expiry);
        $out['licence_days_left'] = $expiry ? L::daysLeft($expiry) : null;
        // Whether he may sign in to the drivers' app (Drivers → App PIN); never the PIN itself.
        $out['app'] = $row->getAttribute('pin_hash') !== null;
        unset($out['pin_hash']);
        $out['photo_url'] = $row->getAttribute('photo_id') ? '/api/files/'.$row->getAttribute('photo_id').'/download' : null;
        $out['licence_photo_url'] = $row->getAttribute('licence_photo_id') ? '/api/files/'.$row->getAttribute('licence_photo_id').'/download' : null;

        return $out;
    }
}
