<?php

declare(strict_types=1);

namespace App\Modules\Transport\Console;

use App\Modules\Tenancy\Models\Company;
use App\Modules\Transport\Models\TmsDriver;
use App\Modules\Transport\Models\TmsDriverVehicle;
use App\Modules\Transport\Models\TmsVehicle;
use App\Modules\Transport\Models\TmsVehiclePaper;
use App\Modules\Transport\Support\TransportLists;
use App\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * norbangroup-erp's Transport data into a company (plan 39/01 §6; user,
 * 2026-12-01/02): the vehicle register with its paper expiries (51), the
 * company drivers by employee code with their vehicles (13), and the old
 * workshop bills with their lines (~2,488 bills). Rental vendors, fuel and
 * old trips are not brought over (user, 2026-12-02).
 *
 * Reads the three seeder data files of norbangroup-erp (tms_vehicles.php,
 * tms_company_drivers.php, tms_maintenance.php) from a folder — never that
 * project's database or .env. Safe to run again: a vehicle is matched by its
 * registration number, a driver by employee code, a bill by vehicle + bill no
 * + date, and what is already here is left as it is. `--dry-run` reports what
 * would come in, and what does not match, without saving anything.
 */
class ImportNorbanTransport extends Command
{
    protected $signature = 'transport:import-norban {company : company code} {dir=storage/app/imports/norban-tms : folder holding the three data files} {--dry-run : report only, save nothing}';

    protected $description = 'Import norbangroup-erp\'s vehicles, company drivers and maintenance bills into a company\'s Transport module.';

    private const CATEGORY = ['jeep' => 'JEEP', 'sedan' => 'SEDAN', 'microbus' => 'MICROBUS', 'pickup' => 'PICKUP', 'bus' => 'BUS', 'truck' => 'TRUCK', 'covered_van' => 'COVERED_VAN', 'motorcycle' => 'MOTORCYCLE'];

    private const FUEL = ['octen' => 'OCTANE', 'octane' => 'OCTANE', 'petrol' => 'PETROL', 'diesel' => 'DIESEL', 'cng' => 'CNG', 'lpg / octen' => 'LPG', 'lpg' => 'LPG', 'elec / octen' => 'HYBRID', 'electric' => 'ELECTRIC'];

    /** The bills' unit words → a units_of_measure code; anything else keeps its own word. */
    private const UNITS = ['ltr' => 'LTR', 'lit' => 'LTR', 'litre' => 'LTR', 'pcs' => 'PCS', 'unit' => 'PCS', 'part' => 'PCS', 'kg' => 'KG', 'kgs' => 'KG', 'set' => 'SET', 'feet' => 'FEET', 'ft' => 'FEET', 'fit' => 'FEET', 'sft' => 'SFT', 'inch' => 'INCH', 'can' => 'TIN'];

    private const PAPERS = ['fitness_expires_at' => 'FITNESS', 'tax_token_expires_at' => 'TAX_TOKEN', 'insurance_expires_at' => 'INSURANCE', 'route_permit_expires_at' => 'ROUTE_PERMIT'];

    /** @var array<string, int> */
    private array $made = [];

    /** @var array<string, list<string>> */
    private array $unmatched = [];

    public function handle(TenantContext $context): int
    {
        $company = Company::query()->where('code', $this->argument('company'))->firstOrFail();
        $context->set($company->id, DB::table('factories')->where('company_id', $company->id)->pluck('id')->all());
        $dir = rtrim((string) $this->argument('dir'), '/\\');
        $dir = str_starts_with($dir, '/') || preg_match('/^[A-Za-z]:/', $dir) ? $dir : base_path($dir);
        foreach (['tms_vehicles.php', 'tms_company_drivers.php', 'tms_maintenance.php'] as $file) {
            if (! is_file("{$dir}/{$file}")) {
                $this->error("Missing {$dir}/{$file}");

                return self::FAILURE;
            }
        }
        $dry = (bool) $this->option('dry-run');

        DB::beginTransaction();
        try {
            $vehicles = $this->vehicles($company->id, require "{$dir}/tms_vehicles.php");
            $this->drivers($company->id, require "{$dir}/tms_company_drivers.php", $vehicles);
            $this->bills($company->id, require "{$dir}/tms_maintenance.php", $vehicles);
            $dry ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->info(($dry ? '[dry run — nothing saved] ' : '')."{$company->code}:");
        foreach ($this->made as $what => $count) {
            $this->line("  {$what}: {$count}");
        }
        foreach ($this->unmatched as $what => $values) {
            $values = array_count_values($values);
            $this->warn("  not matched — {$what}: ".implode(', ', array_map(fn ($v, $n) => $n > 1 ? "{$v} (×{$n})" : $v, array_keys($values), $values)));
        }

        return self::SUCCESS;
    }

    /** @return array<string, string> reg no => vehicle id */
    private function vehicles(string $companyId, array $rows): array
    {
        $factories = DB::table('factories')->where('company_id', $companyId)->get(['id', 'code', 'name']);
        $factoryOf = function (?string $unit) use ($factories): ?string {
            $key = strtolower(preg_replace('/\W+/', '', (string) $unit));
            foreach ($factories as $f) {
                if ($key !== '' && ($key === strtolower(preg_replace('/\W+/', '', (string) $f->code)) || $key === strtolower(preg_replace('/\W+/', '', (string) $f->name)))) {
                    return $f->id;
                }
            }

            return null;
        };
        $ids = TmsVehicle::query()->pluck('id', 'reg_no')->all();

        foreach ($rows as $r) {
            $reg = TransportLists::regNo((string) $r['reg_number']);
            if ($reg === '') {
                continue;
            }
            if (! isset($ids[$reg])) {
                $category = self::CATEGORY[strtolower((string) ($r['vehicle_category'] ?? ''))] ?? 'OTHER';
                $factory = $factoryOf($r['unit'] ?? null);
                if (! $factory && ! empty($r['unit'])) {
                    $this->unmatched['unit (kept as text)'][] = (string) $r['unit'];
                }
                $fuel = self::FUEL[strtolower(trim((string) ($r['fuel_type'] ?? '')))] ?? null;
                if (! $fuel && ! empty($r['fuel_type'])) {
                    $this->unmatched['fuel'][] = (string) $r['fuel_type'];
                }
                $vehicle = TmsVehicle::query()->create([
                    'reg_no' => $reg, 'name' => (string) $r['name'], 'category' => $category,
                    'ownership' => strtolower((string) ($r['type'] ?? 'own')) === 'rental' ? 'RENTAL' : 'OWN',
                    'factory_id' => $factory, 'unit_label' => $factory ? null : ($r['unit'] ?? null),
                    'seats' => $r['passenger_capacity'] ?? null, 'model_year' => $r['model_year'] ?? null,
                    'purchase_date' => $this->day($r['purchase_date'] ?? null), 'registration_date' => $this->day($r['registration_date'] ?? null),
                    'engine_cc' => $r['engine_cc'] ?? null, 'fuel_type' => $fuel,
                    'purchase_value' => isset($r['purchase_value']) ? (float) str_replace(',', '', (string) $r['purchase_value']) : null,
                    'licence_class' => TransportLists::CATEGORY_LICENCE[$category] ?? 'LIGHT', 'fine_payer' => 'COMPANY',
                    'status' => 'AVAILABLE', 'remarks' => 'Imported from norbangroup-erp',
                ]);
                $ids[$reg] = $vehicle->id;
                $this->count('vehicles');
            }
            $this->papers($companyId, $ids[$reg], $r);
        }

        return $ids;
    }

    /** Each expiry in the register becomes the vehicle's current paper of that type, unless one is there already. */
    private function papers(string $companyId, string $vehicleId, array $r): void
    {
        $papers = [];
        foreach (self::PAPERS as $field => $type) {
            if (! empty($r[$field])) {
                $papers[$type] = ['expiry_date' => $this->day($r[$field])];
            }
        }
        if (! empty($r['registration_date'])) {
            $papers['REGISTRATION'] = ['issue_date' => $this->day($r['registration_date']), 'remarks' => isset($r['registration_paper_status']) ? 'Paper status: '.$r['registration_paper_status'] : null];
        }
        foreach ($papers as $type => $values) {
            $have = TmsVehiclePaper::query()->where('vehicle_id', $vehicleId)->where('paper_type', $type)->exists();
            if ($have || ($type !== 'REGISTRATION' && empty($values['expiry_date']))) {
                continue;
            }
            TmsVehiclePaper::query()->create(['company_id' => $companyId, 'vehicle_id' => $vehicleId, 'paper_type' => $type, 'is_current' => true] + $values);
            $this->count('vehicle papers');
        }
    }

    /** @param array<string, string> $vehicles */
    private function drivers(string $companyId, array $rows, array $vehicles): void
    {
        foreach ($rows as $r) {
            $code = trim((string) $r['employee_code']);
            $columns = ['id', 'employee_code', 'name', 'mobile', 'nid', 'driving_license_no', 'driving_license_expire'];
            $employee = DB::table('hr_employees')->where('company_id', $companyId)->where('employee_code', $code)->first($columns);
            // The employee code may differ here (HR brought over with new codes) — the phone then tells who it is.
            $phone = substr((string) preg_replace('/\D+/', '', (string) ($r['contact_phone'] ?? '')), -10);
            if (! $employee && strlen($phone) === 10) {
                $byPhone = DB::table('hr_employees')->where('company_id', $companyId)->whereNull('separation_date')
                    ->whereRaw("right(regexp_replace(coalesce(mobile, ''), '\\D', '', 'g'), 10) = ?", [$phone])->limit(2)->get($columns);
                if ($byPhone->count() === 1) {
                    $employee = $byPhone->first();
                    $this->count('drivers matched by phone');
                }
            }
            if (! $employee) {
                $this->unmatched['driver employee code'][] = $code;

                continue;
            }
            $driver = TmsDriver::query()->where('employee_id', $employee->id)->first();
            if (! $driver) {
                $driver = TmsDriver::query()->create([
                    'driver_type' => 'COMPANY', 'employee_id' => $employee->id, 'driver_code' => (string) $employee->employee_code,
                    'name' => (string) $employee->name, 'phone' => $r['contact_phone'] ?: $employee->mobile, 'nid' => $employee->nid,
                    'licence_no' => $employee->driving_license_no, 'licence_expiry' => $employee->driving_license_expire, 'active' => true,
                ]);
                $this->count('company drivers');
            }
            foreach ((array) ($r['vehicles'] ?? []) as $reg) {
                $vehicleId = $vehicles[TransportLists::regNo((string) $reg)] ?? null;
                if (! $vehicleId) {
                    $this->unmatched['driver vehicle'][] = (string) $reg;

                    continue;
                }
                if (! TmsDriverVehicle::query()->where('driver_id', $driver->id)->where('vehicle_id', $vehicleId)->exists()) {
                    TmsDriverVehicle::query()->create(['company_id' => $companyId, 'driver_id' => $driver->id, 'vehicle_id' => $vehicleId]);
                    $this->count('driver vehicles');
                }
            }
        }
    }

    /** @param array<string, string> $vehicles */
    private function bills(string $companyId, array $byVehicle, array $vehicles): void
    {
        $now = now();
        // Each workshop once, compared trimmed and ignoring case; a new name becomes a workshop.
        $workshops = DB::table('tms_workshops')->where('company_id', $companyId)->get(['id', 'name'])->mapWithKeys(fn ($w) => [mb_strtolower($w->name) => $w->id])->all();
        $workshopOf = function (?string $name) use (&$workshops, $companyId, $now): ?string {
            $name = trim((string) preg_replace('/\s+/', ' ', (string) $name));
            if ($name === '') {
                return null;
            }
            $key = mb_strtolower($name);
            if (! isset($workshops[$key])) {
                $serial = (int) DB::table('tms_workshops')->where('company_id', $companyId)->where('code', 'like', 'WS-%')->count() + 1;
                $workshops[$key] = strtolower((string) Str::ulid());
                DB::table('tms_workshops')->insert(['id' => $workshops[$key], 'company_id' => $companyId, 'code' => 'WS-'.str_pad((string) $serial, 3, '0', STR_PAD_LEFT),
                    'name' => $name, 'active' => true, 'created_at' => $now, 'updated_at' => $now]);
                $this->count('workshops');
            }

            return $workshops[$key];
        };
        $have = DB::table('tms_maintenance_bills')->where('company_id', $companyId)->get(['vehicle_id', 'bill_no', 'bill_date'])
            ->mapWithKeys(fn ($b) => [$b->vehicle_id.'|'.$b->bill_no.'|'.substr((string) $b->bill_date, 0, 10) => true])->all();

        foreach ($byVehicle as $reg => $data) {
            $vehicleId = $vehicles[TransportLists::regNo((string) $reg)] ?? null;
            if (! $vehicleId) {
                $this->unmatched['bill vehicle'][] = (string) $reg;

                continue;
            }
            $bills = [];
            $lines = [];
            foreach ((array) ($data['bills'] ?? []) as $b) {
                $no = trim((string) ($b['bill_no'] ?? ''));
                $date = $this->day($b['bill_date'] ?? null);
                if ($no === '' || $date === null) {
                    $this->count('bills skipped (no bill no or date)');

                    continue;
                }
                $key = "{$vehicleId}|{$no}|{$date}";
                if (isset($have[$key])) {
                    $this->count('bills already here');

                    continue;
                }
                $have[$key] = true;
                $id = strtolower((string) Str::ulid());
                $total = 0.0;
                foreach (array_values((array) ($b['items'] ?? [])) as $i => $item) {
                    $amount = (float) ($item['amount'] ?? 0);
                    $total += $amount;
                    $lines[] = [
                        'id' => strtolower((string) Str::ulid()), 'bill_id' => $id, 'line_no' => $i + 1,
                        'item_name' => mb_substr(trim((string) ($item['item_name'] ?? '')), 0, 255) ?: '-',
                        'quantity' => $item['quantity'] ?? null, 'unit' => $this->unit($item['unit'] ?? null), 'amount' => $amount,
                        'created_at' => $now, 'updated_at' => $now,
                    ];
                }
                $bills[] = [
                    'id' => $id, 'company_id' => $companyId, 'vehicle_id' => $vehicleId, 'bill_no' => mb_substr($no, 0, 64), 'bill_date' => $date,
                    'month_of' => isset($b['month_of']) ? mb_substr((string) $b['month_of'], 0, 16) : null,
                    'workshop_name' => $b['workshop_name'] ?? null, 'workshop_id' => $workshopOf($b['workshop_name'] ?? null), 'paid_by' => strtoupper((string) ($b['paid_by'] ?? 'company')),
                    'total_amount' => round($total, 2), 'source' => 'IMPORT', 'created_at' => $now, 'updated_at' => $now,
                ];
            }
            foreach (array_chunk($bills, 500) as $chunk) {
                DB::table('tms_maintenance_bills')->insert($chunk);
            }
            foreach (array_chunk($lines, 1000) as $chunk) {
                DB::table('tms_maintenance_bill_lines')->insert($chunk);
            }
            $this->count('maintenance bills', count($bills));
            $this->count('maintenance bill lines', count($lines));
        }
    }

    private function unit(mixed $word): ?string
    {
        $word = trim((string) $word);
        if ($word === '') {
            return null;
        }

        return self::UNITS[strtolower($word)] ?? mb_substr($word, 0, 16);
    }

    /** "10/Jan/23", "1-Jan-27", "2026-05-05" → Y-m-d. */
    private function day(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        foreach (['Y-m-d', 'j/M/y', 'j-M-y', 'd/M/y', 'd-M-y', 'j/M/Y', 'j-M-Y', 'd/m/Y'] as $format) {
            try {
                $date = CarbonImmutable::createFromFormat('!'.$format, $value);
            } catch (\Throwable) {
                continue;
            }
            if ($date instanceof CarbonImmutable && $date->format($format) === $value) {
                return $date->format('Y-m-d');
            }
        }
        $this->unmatched['date'][] = $value;

        return null;
    }

    private function count(string $what, int $by = 1): void
    {
        $this->made[$what] = ($this->made[$what] ?? 0) + $by;
    }
}
