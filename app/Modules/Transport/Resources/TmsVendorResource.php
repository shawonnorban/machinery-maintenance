<?php

declare(strict_types=1);

namespace App\Modules\Transport\Resources;

use App\Modules\Transport\Models\TmsDriver;
use App\Modules\Transport\Models\TmsVehicle;
use App\Modules\Transport\Models\TmsVendor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Rental Vendors: who hires out vehicles and drivers. Transport's own list,
 * not Machinery's vendors — the module is sold on its own (plan 39/01).
 */
class TmsVendorResource extends TransportResource
{
    public function key(): string
    {
        return 'transport-vendors';
    }

    public function model(): string
    {
        return TmsVendor::class;
    }

    public function columns(): array
    {
        return ['code', 'name', 'contact_person', 'phone', 'email', 'address', 'trade_license_no', 'remarks', 'active'];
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
        return TmsVendor::query()->orderBy('code');
    }

    public function rules(?Model $row): array
    {
        return [
            'code' => ['nullable', 'string', 'max:32', $this->uniqueIn('code', $row, 'transport.v.code_taken')],
            'name' => [$row ? 'sometimes' : 'required', 'string', 'max:255'],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:2000'],
            'trade_license_no' => ['nullable', 'string', 'max:64'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    public function beforeSave(array $data, ?Model $row): array
    {
        if (array_key_exists('code', $data)) {
            $data['code'] = filled($data['code']) ? strtoupper(trim((string) $data['code'])) : null;
        }
        if (! $row && empty($data['code'])) {
            $data['code'] = $this->nextNumber('code', 'VEN-', 3);
        }
        if ($row && array_key_exists('code', $data) && $data['code'] === null) {
            unset($data['code']);
        }

        return $data;
    }

    public function present(Model $row): array
    {
        $out = parent::present($row);
        $out['vehicles'] = TmsVehicle::query()->where('vendor_id', $row->getKey())->count();
        $out['drivers'] = TmsDriver::query()->where('vendor_id', $row->getKey())->count();

        return $out;
    }
}
