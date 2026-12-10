<?php

declare(strict_types=1);

namespace App\Modules\Transport\Resources;

use App\Modules\Transport\Models\TmsVehiclePaper;
use App\Modules\Transport\Support\TransportLedger;
use App\Modules\Transport\Support\TransportLists as L;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Vehicle Papers: fitness, tax token, insurance, route permit and
 * registration with their expiry. Renewing adds a new paper of the same type;
 * the one it replaces stays as history (no longer current). Listed by expiry,
 * so what is due comes first.
 */
class TmsVehiclePaperResource extends TransportResource
{
    public function key(): string
    {
        return 'transport-papers';
    }

    public function model(): string
    {
        return TmsVehiclePaper::class;
    }

    public function columns(): array
    {
        return ['vehicle_id', 'paper_type', 'reference_no', 'issue_date', 'expiry_date', 'cost', 'is_current', 'remarks'];
    }

    public function booleans(): array
    {
        return ['is_current'];
    }

    public function query(): Builder
    {
        return TmsVehiclePaper::query()->orderByDesc('is_current')->orderByRaw('expiry_date asc nulls last');
    }

    public function rules(?Model $row): array
    {
        $required = $row ? 'sometimes' : 'required';

        return [
            'vehicle_id' => [$required, $this->own('tms_vehicles')],
            'paper_type' => [$required, Rule::in(L::PAPER_TYPES)],
            'reference_no' => ['nullable', 'string', 'max:64'],
            'issue_date' => ['nullable', 'date'],
            'expiry_date' => ['nullable', 'date', 'after_or_equal:issue_date'],
            'cost' => ['nullable', 'numeric', 'min:0'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function beforeSave(array $data, ?Model $row): array
    {
        // A vehicle and type of an existing paper stay — a renewal is a new paper.
        if ($row) {
            unset($data['vehicle_id'], $data['paper_type'], $data['is_current']);

            return $data;
        }
        if (($data['paper_type'] ?? null) !== 'REGISTRATION' && empty($data['expiry_date'])) {
            throw ValidationException::withMessages(['expiry_date' => __('transport.v.expiry_required')]);
        }

        return ['is_current' => true, 'created_by' => $this->actingUserId()] + $data;
    }

    /** The new paper replaces the vehicle's current one of its type. */
    public function afterSave(Model $row, bool $created): void
    {
        if ($created) {
            TmsVehiclePaper::query()->where('vehicle_id', $row->getAttribute('vehicle_id'))->where('paper_type', $row->getAttribute('paper_type'))
                ->whereKeyNot($row->getKey())->where('is_current', true)->update(['is_current' => false]);
        }
        TransportLedger::paper($row);
    }

    public function present(Model $row): array
    {
        $out = parent::present($row);
        $vehicle = DB::table('tms_vehicles')->where('id', $row->getAttribute('vehicle_id'))->first(['reg_no', 'name']);
        $out['reg_no'] = $vehicle?->reg_no;
        $out['vehicle'] = $vehicle ? $vehicle->reg_no.' — '.$vehicle->name : null;
        $expiry = $row->getAttribute('expiry_date');
        $out['days_left'] = $expiry ? L::daysLeft($expiry) : null;
        $out['state'] = $row->getAttribute('is_current') ? L::dueState($expiry) : 'HISTORY';

        return $out;
    }
}
