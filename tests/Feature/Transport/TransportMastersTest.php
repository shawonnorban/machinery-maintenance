<?php

declare(strict_types=1);

namespace Tests\Feature\Transport;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Support\LicensedModules;
use App\Modules\Tenancy\Models\Company;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TenantFixture;
use Tests\TestCase;

/**
 * Transport step 1 (AnnotechERP 39): the module is sold separately (off until
 * the platform switches it on), the fleet lists and their rules — one
 * registration number per company, rental vehicles need a vendor and only
 * they may charge a fine to it, a renewed paper keeps the old one as history,
 * company drivers come from HR, rental drivers get RD- codes, a contract's
 * billing type decides its amounts, one pay setting per driver type and date
 * — and the norbangroup-erp import.
 */
class TransportMastersTest extends TestCase
{
    use RefreshDatabase;

    private Company $delta;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        LicensedModules::forget();
        $this->delta = TenantFixture::company('Delta Apparels Ltd', 'DAL');
        TenantFixture::factory($this->delta, 'Norban Comtex Ltd', 'NCL');
        TenantFixture::actingAsTenant($this->delta);
        $this->owner = TenantFixture::user($this->delta, 'COMPANY_OWNER', 'owner@delta.test');
    }

    public function test_the_module_is_off_until_the_platform_switches_it_on(): void
    {
        $this->as()->getJson('/api/v1/erp/transport-vehicles')->assertForbidden();
        $this->enable();
        $this->as()->getJson('/api/v1/erp/transport-vehicles')->assertOk();
        $this->as()->getJson('/api/v1/transport/options')->assertOk()->assertJsonPath('data.factories.0.code', 'NCL');
    }

    public function test_vehicles_keep_one_registration_and_rental_rules(): void
    {
        $this->enable();
        $this->as()->postJson('/api/v1/erp/transport-vehicles', ['reg_no' => 'dm gha 22  1042', 'name' => 'BMW Jeep', 'category' => 'JEEP'])
            ->assertCreated()->assertJsonPath('data.reg_no', 'DM-GHA-22-1042')->assertJsonPath('data.licence_class', 'LIGHT')
            ->assertJsonPath('data.ownership', 'OWN')->assertJsonPath('data.fine_payer', 'COMPANY');
        $this->as()->postJson('/api/v1/erp/transport-vehicles', ['reg_no' => 'DM-GHA-22-1042', 'name' => 'Again', 'category' => 'JEEP'])
            ->assertUnprocessable()->assertJsonValidationErrors('reg_no');
        // A bus asks a heavy licence of its driver unless told otherwise.
        $this->as()->postJson('/api/v1/erp/transport-vehicles', ['reg_no' => 'DM-BA-11-0001', 'name' => 'Staff Bus', 'category' => 'BUS', 'seats' => 40])
            ->assertCreated()->assertJsonPath('data.licence_class', 'HEAVY');

        // A rental vehicle names its vendor; only a rental vehicle charges a fine to the vendor.
        $this->as()->postJson('/api/v1/erp/transport-vehicles', ['reg_no' => 'DM-CHA-15-7788', 'name' => 'Hiace', 'category' => 'MICROBUS', 'ownership' => 'RENTAL'])
            ->assertUnprocessable()->assertJsonValidationErrors('vendor_id');
        $this->as()->postJson('/api/v1/erp/transport-vehicles', ['reg_no' => 'DM-CHA-15-7789', 'name' => 'Noah', 'category' => 'MICROBUS', 'fine_payer' => 'VENDOR'])
            ->assertUnprocessable()->assertJsonValidationErrors('fine_payer');
        $vendor = $this->as()->postJson('/api/v1/erp/transport-vendors', ['name' => 'Rahman Rent-A-Car'])->assertCreated()->assertJsonPath('data.code', 'VEN-001')->json('data.id');
        $this->as()->postJson('/api/v1/erp/transport-vehicles', ['reg_no' => 'DM-CHA-15-7788', 'name' => 'Hiace', 'category' => 'MICROBUS', 'ownership' => 'RENTAL', 'vendor_id' => $vendor, 'fine_payer' => 'VENDOR'])
            ->assertCreated()->assertJsonPath('data.vendor', 'Rahman Rent-A-Car');
        $this->assertSame(1, collect($this->as()->getJson('/api/v1/erp/transport-vendors')->json('data'))->first()['vehicles']);

        // Nothing is deleted — a vehicle is disposed.
        $id = collect($this->as()->getJson('/api/v1/erp/transport-vehicles')->json('data'))->firstWhere('reg_no', 'DM-BA-11-0001')['id'];
        $this->as()->deleteJson("/api/v1/erp/transport-vehicles/{$id}")->assertStatus(405);
        // Disposed needs the day and how (step 5).
        $this->as()->patchJson("/api/v1/erp/transport-vehicles/{$id}", ['status' => 'DISPOSED'])->assertUnprocessable()->assertJsonValidationErrors('disposed_on');
        $this->as()->patchJson("/api/v1/erp/transport-vehicles/{$id}", ['status' => 'DISPOSED', 'disposed_on' => '2026-11-30', 'disposal_kind' => 'SCRAPPED'])->assertOk()->assertJsonPath('data.status', 'DISPOSED');
    }

    public function test_a_renewed_paper_keeps_the_old_one_as_history(): void
    {
        $this->enable();
        $vehicle = $this->as()->postJson('/api/v1/erp/transport-vehicles', ['reg_no' => 'DM-GA-42-0117', 'name' => 'Mercedes', 'category' => 'SEDAN'])->json('data.id');
        $this->as()->postJson('/api/v1/erp/transport-papers', ['vehicle_id' => $vehicle, 'paper_type' => 'FITNESS'])->assertUnprocessable()->assertJsonValidationErrors('expiry_date');
        $old = $this->as()->postJson('/api/v1/erp/transport-papers', ['vehicle_id' => $vehicle, 'paper_type' => 'FITNESS', 'expiry_date' => now()->subDays(3)->toDateString()])
            ->assertCreated()->assertJsonPath('data.state', 'EXPIRED')->json('data.id');
        $this->assertSame('EXPIRED', $this->as()->getJson('/api/v1/erp/transport-vehicles')->json('data.0.papers_state'));

        $this->as()->postJson('/api/v1/erp/transport-papers', ['vehicle_id' => $vehicle, 'paper_type' => 'FITNESS', 'issue_date' => now()->toDateString(), 'expiry_date' => now()->addDays(20)->toDateString(), 'cost' => 3500])
            ->assertCreated()->assertJsonPath('data.state', 'DUE')->assertJsonPath('data.is_current', true);
        $this->assertSame('HISTORY', $this->as()->getJson("/api/v1/erp/transport-papers/{$old}")->json('data.state'));
        $this->assertSame('DUE', $this->as()->getJson('/api/v1/erp/transport-vehicles')->json('data.0.papers_state'));
        // An edit cannot move a paper to another vehicle or type.
        $this->as()->patchJson("/api/v1/erp/transport-papers/{$old}", ['paper_type' => 'INSURANCE', 'remarks' => 'old'])->assertOk()->assertJsonPath('data.paper_type', 'FITNESS');
    }

    public function test_company_drivers_come_from_hr_and_rental_drivers_get_a_code(): void
    {
        $this->enable();
        $employee = $this->employee('1708', 'Ismail Sarkar', '01755511898', 'DK-998877');
        $vehicle = $this->as()->postJson('/api/v1/erp/transport-vehicles', ['reg_no' => 'DM-GHA-21-9271', 'name' => 'Noah', 'category' => 'MICROBUS'])->json('data.id');

        $this->as()->postJson('/api/v1/erp/transport-drivers', ['driver_type' => 'COMPANY'])->assertUnprocessable()->assertJsonValidationErrors('employee_id');
        $driver = $this->as()->postJson('/api/v1/erp/transport-drivers', ['driver_type' => 'COMPANY', 'employee_id' => $employee, 'licence_class' => 'LIGHT', 'vehicle_ids' => $vehicle])
            ->assertCreated()->assertJsonPath('data.driver_code', '1708')->assertJsonPath('data.name', 'Ismail Sarkar')
            ->assertJsonPath('data.phone', '01755511898')->assertJsonPath('data.licence_no', 'DK-998877')->assertJsonPath('data.vehicles', ['DM-GHA-21-9271']);
        $this->as()->postJson('/api/v1/erp/transport-drivers', ['driver_type' => 'COMPANY', 'employee_id' => $employee])->assertUnprocessable()->assertJsonValidationErrors('employee_id');
        $this->assertSame(['Ismail Sarkar'], $this->as()->getJson('/api/v1/erp/transport-vehicles')->json('data.0.drivers'));
        // The vehicles are replaced on an edit; the type stays.
        $this->as()->patchJson("/api/v1/erp/transport-drivers/{$driver->json('data.id')}", ['vehicle_ids' => '', 'driver_type' => 'RENTAL'])
            ->assertOk()->assertJsonPath('data.vehicles', [])->assertJsonPath('data.driver_type', 'COMPANY');

        $vendor = $this->as()->postJson('/api/v1/erp/transport-vendors', ['name' => 'Rahman Rent-A-Car'])->json('data.id');
        $this->as()->postJson('/api/v1/erp/transport-drivers', ['driver_type' => 'RENTAL', 'name' => 'Jalal'])->assertUnprocessable()->assertJsonValidationErrors('vendor_id');
        $this->as()->postJson('/api/v1/erp/transport-drivers', ['driver_type' => 'RENTAL', 'vendor_id' => $vendor])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->as()->postJson('/api/v1/erp/transport-drivers', ['driver_type' => 'RENTAL', 'vendor_id' => $vendor, 'name' => 'Jalal Uddin', 'licence_expiry' => now()->addDays(10)->toDateString()])
            ->assertCreated()->assertJsonPath('data.driver_code', 'RD-0001')->assertJsonPath('data.licence_state', 'DUE')->assertJsonPath('data.vendor', 'Rahman Rent-A-Car');
        $this->as()->postJson('/api/v1/erp/transport-drivers', ['driver_type' => 'RENTAL', 'vendor_id' => $vendor, 'name' => 'Kamal'])->assertCreated()->assertJsonPath('data.driver_code', 'RD-0002');
    }

    public function test_a_contract_is_billed_the_way_the_user_picks(): void
    {
        $this->enable();
        $vendor = $this->as()->postJson('/api/v1/erp/transport-vendors', ['name' => 'Rahman Rent-A-Car'])->json('data.id');
        $other = $this->as()->postJson('/api/v1/erp/transport-vendors', ['name' => 'Other Rent'])->json('data.id');
        $rental = $this->as()->postJson('/api/v1/erp/transport-vehicles', ['reg_no' => 'DM-CHA-15-7788', 'name' => 'Hiace', 'category' => 'MICROBUS', 'ownership' => 'RENTAL', 'vendor_id' => $vendor])->json('data.id');
        $own = $this->as()->postJson('/api/v1/erp/transport-vehicles', ['reg_no' => 'DM-GA-11-0001', 'name' => 'Own', 'category' => 'SEDAN'])->json('data.id');

        $this->as()->postJson('/api/v1/erp/transport-contracts', ['vendor_id' => $vendor, 'billing_type' => 'KM', 'start_date' => '2026-12-01'])->assertUnprocessable()->assertJsonValidationErrors('rate');
        $this->as()->postJson('/api/v1/erp/transport-contracts', ['vendor_id' => $vendor, 'billing_type' => 'MONTHLY', 'rate' => 20, 'start_date' => '2026-12-01'])->assertUnprocessable()->assertJsonValidationErrors('monthly_amount');
        $this->as()->postJson('/api/v1/erp/transport-contracts', ['vendor_id' => $vendor, 'vehicle_id' => $own, 'billing_type' => 'DAY', 'rate' => 3000, 'start_date' => '2026-12-01'])->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
        $this->as()->postJson('/api/v1/erp/transport-contracts', ['vendor_id' => $other, 'vehicle_id' => $rental, 'billing_type' => 'DAY', 'rate' => 3000, 'start_date' => '2026-12-01'])->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');

        $this->as()->postJson('/api/v1/erp/transport-contracts', ['vendor_id' => $vendor, 'vehicle_id' => $rental, 'billing_type' => 'MONTHLY', 'rate' => 20, 'monthly_amount' => 65000, 'km_limit' => 3000, 'extra_km_rate' => 18, 'start_date' => '2026-12-01'])
            ->assertCreated()->assertJsonPath('data.contract_no', 'RC-0001')->assertJsonPath('data.rate', null)->assertJsonPath('data.monthly_amount', '65000.00')->assertJsonPath('data.state', 'RUNNING');
        $this->as()->postJson('/api/v1/erp/transport-contracts', ['vendor_id' => $vendor, 'billing_type' => 'TRIP', 'rate' => 4500, 'km_limit' => 100, 'start_date' => '2026-01-01', 'end_date' => '2026-02-01'])
            ->assertCreated()->assertJsonPath('data.contract_no', 'RC-0002')->assertJsonPath('data.km_limit', null)->assertJsonPath('data.state', 'ENDED');
    }

    public function test_pay_settings_are_per_driver_type_and_date_and_only_setup_changes_them(): void
    {
        $this->enable();
        $row = ['driver_type' => 'COMPANY', 'effective_from' => '2026-12-01', 'duty_start' => '08:00', 'duty_end' => '17:00', 'night_bill_after' => '22:00', 'night_bill_amount' => 300, 'holiday_duty_amount' => 500, 'ot_rate' => 80];
        $this->as()->postJson('/api/v1/erp/transport-settings', $row)->assertCreated()->assertJsonPath('data.duty_limit_hours', '12.0')->assertJsonPath('data.state', 'CURRENT')->assertJsonPath('data.ot_mode', 'HOURLY');
        $this->as()->postJson('/api/v1/erp/transport-settings', $row)->assertUnprocessable()->assertJsonValidationErrors('effective_from');
        // Rental drivers have their own limits and rates.
        $this->as()->postJson('/api/v1/erp/transport-settings', ['driver_type' => 'RENTAL', 'duty_end' => '18:00', 'night_bill_after' => '21:00', 'duty_limit_hours' => 10] + $row)->assertCreated()->assertJsonPath('data.duty_limit_hours', '10.0');
        $this->as()->postJson('/api/v1/erp/transport-settings', ['effective_from' => '2027-01-01', 'night_bill_amount' => 350] + $row)->assertCreated()->assertJsonPath('data.state', 'UPCOMING');
        $this->as()->postJson('/api/v1/erp/transport-settings', ['duty_end' => '5 pm'] + $row)->assertUnprocessable()->assertJsonValidationErrors('duty_end');

        $manager = app(IssueApiToken::class)->forUser(TenantFixture::user($this->delta, 'FACTORY_MANAGER', 'manager@delta.test'), $this->delta->id, 'Test token')['plain'];
        $this->withToken($manager)->getJson('/api/v1/erp/transport-vehicles')->assertOk();
        $this->withToken($manager)->postJson('/api/v1/erp/transport-vendors', ['name' => 'X'])->assertForbidden();
        $this->withToken($manager)->postJson('/api/v1/erp/transport-settings', ['effective_from' => '2027-02-01'] + $row)->assertForbidden();
        $admin = app(IssueApiToken::class)->forUser(TenantFixture::user($this->delta, 'FACTORY_ADMIN', 'admin@delta.test'), $this->delta->id, 'Test token')['plain'];
        $this->withToken($admin)->postJson('/api/v1/erp/transport-settings', ['effective_from' => '2027-02-01'] + $row)->assertCreated();
        $this->withToken($admin)->postJson('/api/v1/erp/transport-destinations', ['name' => 'Chittagong Port', 'distance_km' => 265])->assertCreated()->assertJsonPath('data.code', 'DST-001');
    }

    public function test_the_norbangroup_import_brings_vehicles_drivers_and_bills_once(): void
    {
        $this->enable();
        $this->employee('EMP-000112', 'Ismail Sarkar', '01755511898', null);
        $dir = storage_path('framework/testing/norban-tms-'.Str::random(6));
        @mkdir($dir, 0777, true);
        file_put_contents("{$dir}/tms_vehicles.php", '<?php return '.var_export([
            ['reg_number' => 'DM-GHA-22-1042', 'name' => 'BMW Jeep', 'vehicle_category' => 'jeep', 'unit' => 'NCL', 'model_year' => 2022, 'purchase_date' => '10/Jan/23', 'registration_date' => '10/Jan/23',
                'engine_cc' => 2998, 'fuel_type' => 'Octen', 'purchase_value' => '28,847,000', 'fitness_expires_at' => '1-Jan-27', 'tax_token_expires_at' => '9-Jan-27', 'type' => 'own', 'passenger_capacity' => 5, 'status' => 'available', 'registration_paper_status' => 'ok'],
            ['reg_number' => 'DM-GA-42-0117', 'name' => 'Mercedes Benz', 'vehicle_category' => 'sedan', 'unit' => 'BD Com', 'model_year' => 2018, 'registration_date' => '9/Oct/18', 'engine_cc' => 2000, 'fuel_type' => 'Elec / Octen',
                'insurance_expires_at' => '10-Oct-26', 'type' => 'own', 'passenger_capacity' => 5, 'status' => 'available'],
        ], true).';');
        file_put_contents("{$dir}/tms_company_drivers.php", '<?php return '.var_export([
            ['employee_code' => '1708', 'contact_phone' => '01755511898', 'vehicles' => ['DM-GHA-22-1042', 'DM-XX-00-0000']],
            ['employee_code' => '9999', 'contact_phone' => '01700000000', 'vehicles' => []],
        ], true).';');
        file_put_contents("{$dir}/tms_maintenance.php", '<?php return '.var_export([
            'DM-GHA-22-1042' => ['bills' => [
                ['bill_no' => 'Bill # 75975', 'bill_date' => '2026-05-05', 'month_of' => 'May-2026', 'workshop_name' => 'N.Islam Automobiles', 'paid_by' => 'company', 'items' => [
                    ['item_name' => 'BP Super V', 'quantity' => 15.0, 'unit' => 'Ltr', 'amount' => 12168.0],
                    ['item_name' => 'Brake Service', 'quantity' => 2.0, 'unit' => 'Wheel', 'amount' => 1111.0],
                    ['item_name' => 'General Service & Wash', 'quantity' => null, 'unit' => null, 'amount' => 777.0],
                ]],
            ]],
            'DM-ZZ-11-1111' => ['bills' => []],
        ], true).';');

        $this->artisan('transport:import-norban', ['company' => 'DAL', 'dir' => $dir, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, DB::table('tms_vehicles')->count());

        $this->artisan('transport:import-norban', ['company' => 'DAL', 'dir' => $dir])->assertSuccessful()
            ->expectsOutputToContain('not matched — unit (kept as text): BD Com')->expectsOutputToContain('9999');
        $vehicles = collect($this->as()->getJson('/api/v1/erp/transport-vehicles')->json('data'))->keyBy('reg_no');
        $this->assertSame('NCL', $vehicles['DM-GHA-22-1042']['factory']);
        $this->assertSame('BD Com', $vehicles['DM-GA-42-0117']['factory']);
        $this->assertSame('HYBRID', $vehicles['DM-GA-42-0117']['fuel_type']);
        $this->assertSame('28847000.00', $vehicles['DM-GHA-22-1042']['purchase_value']);
        $this->assertSame('2023-01-10', $vehicles['DM-GHA-22-1042']['purchase_date']);
        $this->assertSame(['Ismail Sarkar'], $vehicles['DM-GHA-22-1042']['drivers']);
        $this->assertSame(3, DB::table('tms_vehicle_papers')->where('vehicle_id', $vehicles['DM-GHA-22-1042']['id'])->count());
        $this->assertSame('2027-01-01', DB::table('tms_vehicle_papers')->where('paper_type', 'FITNESS')->value('expiry_date'));

        $bills = $this->as()->getJson('/api/v1/transport/maintenance-bills?vehicle=DM-GHA-22-1042')->assertOk()
            ->assertJsonPath('data.summary.bills', 1)->assertJsonPath('data.summary.amount', '14056.00')->json('data.rows');
        $this->as()->getJson('/api/v1/transport/maintenance-bills?q=brake')->assertJsonPath('data.summary.bills', 1);
        $this->as()->getJson('/api/v1/transport/maintenance-bills?q=tyre')->assertJsonPath('data.summary.bills', 0);
        $bill = $this->as()->getJson("/api/v1/transport/maintenance-bills/{$bills[0]['id']}")->assertOk()->assertJsonPath('data.paid_by', 'COMPANY')->json('data');
        $this->assertSame(['LTR', 'Wheel', null], array_column($bill['lines'], 'unit'));

        // Management reads them by registration no, vehicle and workshop; a group opens its bills.
        $this->as()->getJson('/api/v1/transport/maintenance-bills/summary?by=reg_no')->assertOk()->assertJsonPath('data.summary.groups', 1)
            ->assertJsonPath('data.rows.0.key', 'DM-GHA-22-1042')->assertJsonPath('data.rows.0.detail', 'BMW Jeep')->assertJsonPath('data.rows.0.bills', 1)
            ->assertJsonPath('data.rows.0.amount', '14056.00')->assertJsonPath('data.rows.0.workshops', 1);
        $this->as()->getJson('/api/v1/transport/maintenance-bills/summary?by=vehicle')->assertJsonPath('data.rows.0.key', 'BMW Jeep')->assertJsonPath('data.rows.0.detail', 'DM-GHA-22-1042');
        $this->as()->getJson('/api/v1/transport/maintenance-bills/summary?by=workshop&q=tyre')->assertJsonPath('data.summary.groups', 0);
        $this->as()->getJson('/api/v1/transport/maintenance-bills/summary?by=workshop')->assertJsonPath('data.rows.0.key', 'N.Islam Automobiles')->assertJsonPath('data.rows.0.vehicles', 1);
        $this->as()->getJson('/api/v1/transport/maintenance-bills?workshop=N.Islam%20Automobiles')->assertJsonPath('data.summary.bills', 1);
        $this->as()->getJson('/api/v1/transport/maintenance-bills?vehicle_name=Mercedes%20Benz')->assertJsonPath('data.summary.bills', 0);
        $this->as()->getJson('/api/v1/transport/maintenance-bills/summary?by=month')->assertUnprocessable();

        // Run again: nothing comes twice.
        $this->artisan('transport:import-norban', ['company' => 'DAL', 'dir' => $dir])->assertSuccessful()->expectsOutputToContain('bills already here: 1');
        $this->assertSame(2, DB::table('tms_vehicles')->count());
        $this->assertSame(1, DB::table('tms_maintenance_bills')->count());
        $this->assertSame(1, DB::table('tms_drivers')->count());
        array_map('unlink', glob("{$dir}/*.php"));
        @rmdir($dir);
    }

    private function employee(string $code, string $name, ?string $mobile, ?string $licence): string
    {
        if (! DB::table('hr_gazettes')->exists()) {
            DB::table('hr_gazettes')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->delta->id, 'name' => 'RMG 2023', 'effective_date' => '2023-12-01', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('hr_employment_types')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->delta->id, 'name' => 'Staff', 'name_bn' => 'স্টাফ', 'short_name' => 'STF', 'created_at' => now(), 'updated_at' => now()]);
        }
        $id = strtolower((string) Str::ulid());
        DB::table('hr_employees')->insert(['id' => $id, 'company_id' => $this->delta->id, 'employee_code' => $code, 'card_no' => 'C'.$code, 'name' => $name, 'mobile' => $mobile,
            'driving_license_no' => $licence, 'status' => 'ACTIVE', 'active' => true, 'joining_date' => '2026-01-01', 'gazette_id' => DB::table('hr_gazettes')->value('id'),
            'employment_type_id' => DB::table('hr_employment_types')->value('id'), 'gross_a' => 1, 'gross_b' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function enable(): void
    {
        DB::table('company_modules')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->delta->id, 'module_code' => 'TRANSPORT', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        LicensedModules::forget();
    }

    private function as(): static
    {
        return $this->withToken(app(IssueApiToken::class)->forUser($this->owner, $this->delta->id, 'Test token')['plain']);
    }
}
