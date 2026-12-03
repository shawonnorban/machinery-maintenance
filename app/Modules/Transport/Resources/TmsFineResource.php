<?php

declare(strict_types=1);

namespace App\Modules\Transport\Resources;

use App\Modules\Transport\Models\TmsFine;
use App\Modules\Transport\Support\TransportLedger;
use App\Modules\Transport\Support\TransportLists as L;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Traffic Fines (AnnotechERP 39, step 3; user, 2026-12-02): a case against a
 * vehicle — its number, date, reason, amount and the papers the police kept.
 * Who pays was fixed when the vehicle was entered (company, driver, or for a
 * rental vehicle its vendor); a vendor's unpaid fine comes off his monthly
 * bill. Case numbers repeat in no case within the company.
 */
class TmsFineResource extends TransportResource
{
    public function key(): string
    {
        return 'transport-fines';
    }

    public function model(): string
    {
        return TmsFine::class;
    }

    public function columns(): array
    {
        return ['case_no', 'vehicle_id', 'driver_id', 'case_date', 'reason', 'amount', 'payer', 'documents_held', 'status', 'paid_on', 'rental_bill_id', 'remarks'];
    }

    public function defaults(): array
    {
        return ['status' => 'UNPAID'];
    }

    public function query(): Builder
    {
        return TmsFine::query()->orderByRaw("case status when 'UNPAID' then 0 else 1 end")->orderByDesc('case_date');
    }

    public function rules(?Model $row): array
    {
        $required = $row ? 'sometimes' : 'required';

        return [
            'case_no' => [$required, 'string', 'max:64', $this->uniqueIn('case_no', $row, 'transport.fine.v.case_taken', fn (string $v) => trim($v))],
            'vehicle_id' => [$required, $this->own('tms_vehicles')],
            'driver_id' => ['nullable', $this->own('tms_drivers')],
            'case_date' => [$required, 'date'],
            'reason' => [$required, 'string', 'max:255'],
            'amount' => [$required, 'numeric', 'min:0'],
            'payer' => ['nullable', Rule::in(L::FINE_PAYERS)],
            'documents_held' => ['nullable', 'string', 'max:255'],
            'status' => ['sometimes', Rule::in(['UNPAID', 'PAID'])],
            'paid_on' => ['nullable', 'date'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function beforeSave(array $data, ?Model $row): array
    {
        if (isset($data['case_no'])) {
            $data['case_no'] = trim((string) $data['case_no']);
        }
        // The payer fixed on the vehicle, unless the case says otherwise.
        if (! $row && empty($data['payer'])) {
            $data['payer'] = DB::table('tms_vehicles')->where('id', $data['vehicle_id'])->value('fine_payer') ?: 'COMPANY';
        }
        if (array_key_exists('payer', $data) && $data['payer'] === null) {
            unset($data['payer']);
        }
        // The driver of the vehicle when none is named.
        if (! $row && empty($data['driver_id'])) {
            $data['driver_id'] = DB::table('tms_vehicles')->where('id', $data['vehicle_id'])->value('driver_id');
        }
        if (($data['status'] ?? null) === 'PAID' && empty($data['paid_on']) && empty($row?->getAttribute('paid_on'))) {
            $data['paid_on'] = now('Asia/Dhaka')->toDateString();
        }

        return $data;
    }

    public function afterSave(Model $row, bool $created): void
    {
        TransportLedger::fine($row);
    }

    public function present(Model $row): array
    {
        $out = parent::present($row);
        $out['amount'] = $row->getAttribute('amount');
        $out['reg_no'] = DB::table('tms_vehicles')->where('id', $row->getAttribute('vehicle_id'))->value('reg_no');
        $out['driver'] = $row->getAttribute('driver_id') ? DB::table('tms_drivers')->where('id', $row->getAttribute('driver_id'))->value('name') : null;
        $out['rental_bill'] = $row->getAttribute('rental_bill_id') ? DB::table('tms_rental_bills')->where('id', $row->getAttribute('rental_bill_id'))->value('bill_no') : null;

        return $out;
    }
}
