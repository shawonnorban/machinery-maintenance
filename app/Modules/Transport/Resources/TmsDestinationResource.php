<?php

declare(strict_types=1);

namespace App\Modules\Transport\Resources;

use App\Modules\Transport\Models\TmsDestination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Destinations: where trips go, with the one-way distance. Transport → Setup. */
class TmsDestinationResource extends TransportResource
{
    public function key(): string
    {
        return 'transport-destinations';
    }

    public function model(): string
    {
        return TmsDestination::class;
    }

    public function managePermission(): string
    {
        return 'transport.setup';
    }

    public function columns(): array
    {
        return ['code', 'name', 'address', 'distance_km', 'remarks', 'active'];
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
        return TmsDestination::query()->orderBy('code');
    }

    public function rules(?Model $row): array
    {
        return [
            'code' => ['nullable', 'string', 'max:32', $this->uniqueIn('code', $row, 'transport.v.code_taken')],
            'name' => [$row ? 'sometimes' : 'required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:2000'],
            'distance_km' => ['nullable', 'numeric', 'min:0', 'max:9999'],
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
            $data['code'] = $this->nextNumber('code', 'DST-', 3);
        }
        if ($row && array_key_exists('code', $data) && $data['code'] === null) {
            unset($data['code']);
        }

        return $data;
    }
}
