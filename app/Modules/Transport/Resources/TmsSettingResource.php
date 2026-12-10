<?php

declare(strict_types=1);

namespace App\Modules\Transport\Resources;

use App\Modules\Transport\Models\TmsSetting;
use App\Modules\Transport\Support\TransportLists as L;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Driver Pay Settings: for company drivers and rental drivers separately
 * (user, 2026-12-02) — duty hours, the time after which a night bill is
 * due, the night bill, holiday duty bill and OT rate (new amounts, not the
 * source's), and the daily duty limit that only warns. A change is a new row
 * from a date on, so trips before it keep the rates they were made under;
 * a factory row overrides the company-wide one.
 */
class TmsSettingResource extends TransportResource
{
    public function key(): string
    {
        return 'transport-settings';
    }

    public function model(): string
    {
        return TmsSetting::class;
    }

    public function managePermission(): string
    {
        return 'transport.setup';
    }

    public function columns(): array
    {
        return ['factory_id', 'driver_type', 'effective_from', 'duty_start', 'duty_end', 'holiday_mode', 'holiday_duty_amount', 'holiday_rate', 'ot_mode', 'ot_amount', 'ot_rate', 'duty_limit_hours', 'remarks'];
    }

    public function defaults(): array
    {
        return ['duty_limit_hours' => 12, 'holiday_mode' => 'FIXED', 'ot_mode' => 'HOURLY'];
    }

    public function query(): Builder
    {
        return TmsSetting::query()->orderBy('driver_type')->orderByDesc('effective_from');
    }

    public function rules(?Model $row): array
    {
        $required = $row ? 'sometimes' : 'required';
        $time = 'date_format:H:i';

        return [
            'factory_id' => ['nullable', $this->own('factories')],
            'driver_type' => [$required, Rule::in(L::DRIVER_TYPES)],
            'effective_from' => [$required, 'date', $this->oneADay($row)],
            'duty_start' => [$required, $time],
            'duty_end' => [$required, $time],
            // Fixed, by the hour or by the km, for the type; a driver may have his own (user, 2026-12-02). No night bill any more.
            'holiday_mode' => ['sometimes', Rule::in(['FIXED', 'HOURLY', 'KM'])],
            'holiday_duty_amount' => ['sometimes', 'numeric', 'min:0'],
            'holiday_rate' => ['sometimes', 'numeric', 'min:0'],
            'ot_mode' => ['sometimes', Rule::in(['FIXED', 'HOURLY', 'KM'])],
            'ot_amount' => ['sometimes', 'numeric', 'min:0'],
            'ot_rate' => ['sometimes', 'numeric', 'min:0'],
            'duty_limit_hours' => ['sometimes', 'numeric', 'min:1', 'max:24'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** One setting per driver type, factory and date. */
    private function oneADay(?Model $row): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($row): void {
            $type = request()->input('driver_type', $row?->getAttribute('driver_type'));
            $factory = request()->has('factory_id') ? request()->input('factory_id') : $row?->getAttribute('factory_id');
            $taken = TmsSetting::query()->where('driver_type', $type)->whereDate('effective_from', (string) $value)
                ->when($factory, fn ($q) => $q->where('factory_id', $factory), fn ($q) => $q->whereNull('factory_id'))
                ->when($row, fn ($q) => $q->whereKeyNot($row->getKey()))->exists();
            if ($taken) {
                $fail(__('transport.v.setting_taken'));
            }
        };
    }

    public function beforeSave(array $data, ?Model $row): array
    {
        if (! $row) {
            $data['created_by'] = $this->actingUserId();
        }

        return $data;
    }

    public function present(Model $row): array
    {
        $out = parent::present($row);
        foreach (['duty_start', 'duty_end', 'night_bill_after'] as $time) {
            $out[$time] = $row->getAttribute($time) ? substr((string) $row->getAttribute($time), 0, 5) : null;
        }
        foreach (['holiday_duty_amount', 'holiday_rate', 'ot_amount', 'ot_rate', 'duty_limit_hours'] as $number) {
            $out[$number] = $row->getAttribute($number);
        }
        $out['factory'] = $row->getAttribute('factory_id') ? DB::table('factories')->where('id', $row->getAttribute('factory_id'))->value('code') : null;
        // The row in force today for its type and factory.
        $current = TmsSetting::query()->where('driver_type', $row->getAttribute('driver_type'))
            ->when($row->getAttribute('factory_id'), fn ($q, $f) => $q->where('factory_id', $f), fn ($q) => $q->whereNull('factory_id'))
            ->whereDate('effective_from', '<=', now('Asia/Dhaka')->toDateString())->orderByDesc('effective_from')->value('id');
        $out['state'] = $current === $row->getKey() ? 'CURRENT' : ($row->getAttribute('effective_from') > now('Asia/Dhaka')->startOfDay() ? 'UPCOMING' : 'PAST');

        return $out;
    }
}
