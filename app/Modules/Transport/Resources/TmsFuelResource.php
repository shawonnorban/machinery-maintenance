<?php

declare(strict_types=1);

namespace App\Modules\Transport\Resources;

use App\Modules\Transport\Models\TmsFuelEntry;
use App\Modules\Transport\Support\TmsMeter;
use App\Modules\Transport\Support\TransportTime;
use App\Modules\Transport\Support\TransportLedger;
use App\Modules\Transport\Support\TransportLists as L;
use App\Shared\Files\Models\FileAttachment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Fuel (AnnotechERP 39, step 3): each fill with its odometer, litres and
 * price. The km since the vehicle's previous fill over this fill's litres is
 * the km a litre gave (filled to full each time); below the vehicle's norm
 * the fill is flagged. The odometer never goes below the previous fill's,
 * and moves the vehicle's reading on. Entered in Dhaka time.
 */
class TmsFuelResource extends TransportResource
{
    public function key(): string
    {
        return 'transport-fuel';
    }

    public function model(): string
    {
        return TmsFuelEntry::class;
    }

    public function viewPermission(): string
    {
        return 'transport.view';
    }

    public function columns(): array
    {
        return ['vehicle_id', 'driver_id', 'odometer_km', 'litres', 'unit_price', 'amount', 'fuel_type', 'station', 'receipt_photo_id', 'km_since', 'km_per_litre', 'low', 'remarks'];
    }

    public function query(): Builder
    {
        return TmsFuelEntry::query()->orderByDesc('filled_at');
    }

    public function rules(?Model $row): array
    {
        $required = $row ? 'sometimes' : 'required';

        return [
            'vehicle_id' => [$required, $this->own('tms_vehicles')],
            'driver_id' => ['nullable', $this->own('tms_drivers')],
            'filled_at' => [$required, 'date'],
            'odometer_km' => [$required, 'integer', 'min:0', 'max:9999999'],
            'litres' => [$required, 'numeric', 'min:0.1', 'max:9999'],
            'unit_price' => [$required, 'numeric', 'min:0', 'max:9999'],
            'fuel_type' => ['nullable', Rule::in(L::FUELS)],
            'station' => ['nullable', 'string', 'max:255'],
            'receipt_photo_id' => ['nullable', 'string', function (string $a, mixed $v, \Closure $fail): void {
                if (! FileAttachment::query()->whereKey($v)->where('company_id', $this->company())->exists()) {
                    $fail(__('transport.trip.v.photo_required'));
                }
            }],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function beforeSave(array $data, ?Model $row): array
    {
        $vehicle = $data['vehicle_id'] ?? $row?->getAttribute('vehicle_id');
        if (isset($data['filled_at'])) {
            $data['filled_at'] = TransportTime::fromLocal((string) $data['filled_at']);
        }
        $at = $data['filled_at'] ?? $row?->getAttribute('filled_at');
        $km = (int) ($data['odometer_km'] ?? $row?->getAttribute('odometer_km'));
        $litres = (float) ($data['litres'] ?? $row?->getAttribute('litres'));
        $price = (float) ($data['unit_price'] ?? $row?->getAttribute('unit_price'));
        $data['amount'] = round($litres * $price, 2);
        if (! $row) {
            $data['created_by'] = $this->actingUserId();
            $data['fuel_type'] ??= DB::table('tms_vehicles')->where('id', $vehicle)->value('fuel_type');
        }

        // The km a litre gave since the vehicle's previous fill.
        $previous = TmsFuelEntry::query()->where('vehicle_id', $vehicle)->where('filled_at', '<', $at)
            ->when($row, fn ($q) => $q->whereKeyNot($row->getKey()))->orderByDesc('filled_at')->first(['odometer_km', 'filled_at']);
        // A meter changed since that fill: the new meter's first reading is the floor, and the km are the old meter's rest plus the new one's run.
        $change = $at ? TmsMeter::lastChange((string) $vehicle, CarbonImmutable::parse($at)) : null;
        $across = $previous && $change && CarbonImmutable::parse($previous->filled_at)->lessThan(CarbonImmutable::parse($change->changed_at));
        $floor = $across ? (int) $change->new_start_km : ($previous ? (int) $previous->odometer_km : null);
        if ($floor !== null && $km < $floor) {
            throw ValidationException::withMessages(['odometer_km' => __('transport.trip.v.km_below_last', ['km' => number_format($floor)])]);
        }
        $since = ! $previous ? null : ($across ? max(0, (int) $change->old_end_km - (int) $previous->odometer_km) + $km - (int) $change->new_start_km : $km - (int) $previous->odometer_km);
        $data['km_since'] = $since;
        $data['km_per_litre'] = $since !== null && $litres > 0 ? round($since / $litres, 2) : null;
        $norm = DB::table('tms_vehicles')->where('id', $vehicle)->value('km_per_litre_norm');
        $data['low'] = $norm !== null && $data['km_per_litre'] !== null && $data['km_per_litre'] < (float) $norm;

        return $data;
    }

    public function afterSave(Model $row, bool $created): void
    {
        TmsMeter::bump((string) $row->getAttribute('vehicle_id'), (int) $row->getAttribute('odometer_km'), $row->getAttribute('filled_at'));
        TransportLedger::fuel($row);
    }

    public function present(Model $row): array
    {
        $out = parent::present($row);
        $out['filled_at'] = TransportTime::field($row->getAttribute('filled_at'));
        foreach (['litres', 'unit_price', 'amount', 'km_per_litre'] as $n) {
            $out[$n] = $row->getAttribute($n);
        }
        $vehicle = DB::table('tms_vehicles')->where('id', $row->getAttribute('vehicle_id'))->first(['reg_no', 'name', 'km_per_litre_norm']);
        $out['reg_no'] = $vehicle?->reg_no;
        $out['vehicle'] = $vehicle?->name;
        $out['norm'] = $vehicle?->km_per_litre_norm;
        $out['driver'] = $row->getAttribute('driver_id') ? DB::table('tms_drivers')->where('id', $row->getAttribute('driver_id'))->value('name') : null;
        $out['receipt'] = $row->getAttribute('receipt_photo_id') ? '/api/files/'.$row->getAttribute('receipt_photo_id').'/download' : null;

        return $out;
    }
}
