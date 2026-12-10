<?php

declare(strict_types=1);

namespace App\Modules\Transport\Resources;

use App\Modules\Transport\Models\TmsWorkshop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Workshops (Transport → Setup; user, 2026-12-02): the places vehicles are
 * repaired at, picked on a maintenance bill so one workshop is not written
 * several ways. Names unique within the company (ignoring case); a spelling
 * variant is merged into the right one (TmsWorkshopApiController::merge).
 */
class TmsWorkshopResource extends TransportResource
{
    public function key(): string
    {
        return 'transport-workshops';
    }

    public function model(): string
    {
        return TmsWorkshop::class;
    }

    public function managePermission(): string
    {
        return 'transport.setup';
    }

    public function columns(): array
    {
        return ['code', 'name', 'contact_person', 'phone', 'address', 'remarks', 'active'];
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
        return TmsWorkshop::query()->orderByDesc('active')->orderBy('name');
    }

    public function rules(?Model $row): array
    {
        return [
            'code' => ['nullable', 'string', 'max:32', $this->uniqueIn('code', $row, 'transport.v.code_taken')],
            'name' => [$row ? 'sometimes' : 'required', 'string', 'max:255', function (string $attribute, mixed $value, \Closure $fail) use ($row): void {
                // One workshop per name, ignoring case and spacing: "JK  motors" is "JK Motors".
                $name = mb_strtolower((string) preg_replace('/\s+/', ' ', trim((string) $value)));
                $taken = TmsWorkshop::query()->whereRaw('lower(name) = ?', [$name])->when($row, fn ($q) => $q->whereKeyNot($row->getKey()))->exists();
                if ($taken) {
                    $fail(__('transport.ws.v.name_taken'));
                }
            }],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'address' => ['nullable', 'string', 'max:2000'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    public function beforeSave(array $data, ?Model $row): array
    {
        if (isset($data['name'])) {
            $data['name'] = preg_replace('/\s+/', ' ', trim((string) $data['name']));
        }
        if (array_key_exists('code', $data)) {
            $data['code'] = filled($data['code']) ? strtoupper(trim((string) $data['code'])) : null;
        }
        if (! $row && empty($data['code'])) {
            $data['code'] = $this->nextNumber('code', 'WS-', 3);
        }
        if ($row && array_key_exists('code', $data) && $data['code'] === null) {
            unset($data['code']);
        }

        return $data;
    }

    /** A renamed workshop's bills carry the new name (the bills report groups by it). */
    public function afterSave(Model $row, bool $created): void
    {
        if (! $created) {
            DB::table('tms_maintenance_bills')->where('workshop_id', $row->getKey())->update(['workshop_name' => $row->getAttribute('name')]);
        }
    }

    public function present(Model $row): array
    {
        $out = parent::present($row);
        $bills = DB::table('tms_maintenance_bills')->where('workshop_id', $row->getKey())->selectRaw('count(*) as n, coalesce(sum(total_amount), 0) as amount')->first();
        $out['bills'] = (int) $bills->n;
        $out['amount'] = (string) $bills->amount;

        return $out;
    }
}
