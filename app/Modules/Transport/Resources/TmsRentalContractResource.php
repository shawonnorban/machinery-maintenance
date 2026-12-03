<?php

declare(strict_types=1);

namespace App\Modules\Transport\Resources;

use App\Modules\Transport\Models\TmsRentalContract;
use App\Modules\Transport\Support\TransportLists as L;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Rental Contracts: a vendor's vehicle and how it is billed — the user picks
 * by km, by day, a fixed monthly amount (with included km and an extra-km
 * rate) or by trip (user, 2026-12-02). Numbered RC-0001 within the company.
 * The rental driver's night bill and OT are NOT part of it: the driver is
 * paid separately (user, 2026-12-02).
 */
class TmsRentalContractResource extends TransportResource
{
    public function key(): string
    {
        return 'transport-contracts';
    }

    public function model(): string
    {
        return TmsRentalContract::class;
    }

    public function columns(): array
    {
        return ['contract_no', 'vendor_id', 'vehicle_id', 'billing_type', 'rate', 'monthly_amount', 'km_limit', 'extra_km_rate', 'start_date', 'end_date', 'remarks', 'active'];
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
        return TmsRentalContract::query()->orderByDesc('active')->orderByDesc('contract_no');
    }

    public function rules(?Model $row): array
    {
        $required = $row ? 'sometimes' : 'required';

        return [
            'vendor_id' => [$required, $this->own('tms_vendors')],
            'vehicle_id' => ['nullable', $this->own('tms_vehicles')],
            'billing_type' => [$required, Rule::in(L::BILLING_TYPES)],
            'rate' => ['nullable', 'numeric', 'min:0'],
            'monthly_amount' => ['nullable', 'numeric', 'min:0'],
            'km_limit' => ['nullable', 'integer', 'min:0'],
            'extra_km_rate' => ['nullable', 'numeric', 'min:0'],
            'start_date' => [$required, 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    public function beforeSave(array $data, ?Model $row): array
    {
        $type = $data['billing_type'] ?? $row?->getAttribute('billing_type');
        $get = fn (string $key) => array_key_exists($key, $data) ? $data[$key] : $row?->getAttribute($key);
        if ($type === 'MONTHLY') {
            if (! filled($get('monthly_amount'))) {
                throw ValidationException::withMessages(['monthly_amount' => __('transport.v.monthly_required')]);
            }
            $data['rate'] = null;
        } else {
            if (! filled($get('rate'))) {
                throw ValidationException::withMessages(['rate' => __('transport.v.rate_required')]);
            }
            $data['monthly_amount'] = null;
            $data['km_limit'] = null;
            $data['extra_km_rate'] = null;
        }
        // The vehicle must be one the vendor hires out (a rental vehicle of that vendor).
        $vehicle = $get('vehicle_id');
        if ($vehicle) {
            $ok = DB::table('tms_vehicles')->where('id', $vehicle)->where('ownership', 'RENTAL')->where('vendor_id', $get('vendor_id'))->exists();
            if (! $ok) {
                throw ValidationException::withMessages(['vehicle_id' => __('transport.v.vehicle_not_vendors')]);
            }
        }
        if (! $row) {
            $data['contract_no'] = $this->nextNumber('contract_no', 'RC-');
        }

        return $data;
    }

    public function present(Model $row): array
    {
        $out = parent::present($row);
        $out['vendor'] = DB::table('tms_vendors')->where('id', $row->getAttribute('vendor_id'))->value('name');
        $out['reg_no'] = $row->getAttribute('vehicle_id') ? DB::table('tms_vehicles')->where('id', $row->getAttribute('vehicle_id'))->value('reg_no') : null;
        foreach (['rate', 'monthly_amount', 'extra_km_rate'] as $money) {
            $out[$money] = $row->getAttribute($money);
        }
        $end = $row->getAttribute('end_date');
        $out['state'] = ! $row->getAttribute('active') ? 'INACTIVE' : ($end && L::daysLeft($end) < 0 ? 'ENDED' : 'RUNNING');

        return $out;
    }
}
