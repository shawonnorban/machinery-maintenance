<?php

declare(strict_types=1);

namespace Tests\Feature\Transport;

use App\Modules\Accounting\Support\AccountingDefaults;
use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\HrPayroll\Support\SalaryBook;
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
 * Transport step 5 (AnnotechERP 39): its costs reach Finance & Ledger as
 * draft vouchers once their GL source has ledgers (and only what moved); a
 * company driver's approved pay, and a fine he pays, go to HR Payroll on the
 * month's pay period, replaced when sent again; the cost report counts an
 * own vehicle's depreciation; a disposed vehicle can no longer be picked; and
 * a company sees only its own vehicles in the reports.
 */
class TransportReportsTest extends TestCase
{
    use RefreshDatabase;

    private Company $delta;

    private User $owner;

    private string $sedan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        LicensedModules::forget();
        $this->delta = TenantFixture::company('Delta Apparels Ltd', 'DAL');
        TenantFixture::actingAsTenant($this->delta);
        $this->owner = TenantFixture::user($this->delta, 'COMPANY_OWNER', 'owner@delta.test');
        DB::table('company_modules')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->delta->id, 'module_code' => 'TRANSPORT', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        LicensedModules::forget();
        AccountingDefaults::accounts($this->delta->id);
        AccountingDefaults::fiscalYears($this->delta->id);

        $this->sedan = $this->as()->postJson('/api/v1/erp/transport-vehicles', ['reg_no' => 'DM-GA-11-0001', 'name' => 'Toyota Axio', 'category' => 'SEDAN', 'seats' => 4, 'odometer_km' => 1000,
            'purchase_date' => '2025-01-01', 'purchase_value' => 1200000, 'salvage_value' => 200000, 'useful_life_years' => 5])
            ->assertCreated()->assertJsonPath('data.depreciation_year', '200000.00')->json('data.id');
    }

    public function test_transport_costs_post_draft_vouchers_once_their_source_has_ledgers(): void
    {
        $sources = collect($this->as()->getJson('/api/v1/erp/acc-gl-sources')->assertOk()->json('data'));
        $fuel = $sources->firstWhere('link_ref', 'TMS_FUEL');
        $this->assertNotNull($fuel);
        $this->assertTrue($fuel['system']);
        $this->assertNotNull($sources->firstWhere('link_ref', 'TMS_DRIVER_PAY'));

        // No ledgers yet: a fill posts nothing.
        $first = $this->as()->postJson('/api/v1/erp/transport-fuel', ['vehicle_id' => $this->sedan, 'filled_at' => '2026-11-20T09:00', 'odometer_km' => 1000, 'litres' => 10, 'unit_price' => 120])->assertCreated()->json('data.id');
        $this->assertSame(0, DB::table('acc_vouchers')->count());

        [$expense, $cash] = DB::table('acc_accounts')->where('company_id', $this->delta->id)->where('postable', true)->where('active', true)->orderBy('code')->limit(2)->pluck('id')->all();
        $this->as()->postJson('/api/v1/erp/acc-gl-source-lines', ['gl_source_id' => $fuel['id'], 'side' => 'DEBIT', 'account_id' => $expense])->assertCreated();
        $this->as()->postJson('/api/v1/erp/acc-gl-source-lines', ['gl_source_id' => $fuel['id'], 'side' => 'CREDIT', 'account_id' => $cash])->assertCreated();

        $this->as()->postJson('/api/v1/erp/transport-fuel', ['vehicle_id' => $this->sedan, 'filled_at' => '2026-11-25T09:00', 'odometer_km' => 1300, 'litres' => 20, 'unit_price' => 125])->assertCreated();
        $voucher = DB::table('acc_vouchers')->first();
        $this->assertSame('DRAFT', $voucher->posting_status);
        $this->assertSame('2026-11-25', substr((string) $voucher->voucher_date, 0, 10));
        $this->assertStringContainsString('DM-GA-11-0001', $voucher->narration);
        $this->assertEqualsWithDelta(2500, (float) $voucher->total, 0.001);

        // The first fill catches up on its next change, by the whole amount; a correction posts the difference only.
        $this->as()->patchJson("/api/v1/erp/transport-fuel/{$first}", ['litres' => 12])->assertOk();
        $this->assertEqualsWithDelta(1440, (float) DB::table('acc_ledger_postings')->where('source_type', 'tms_fuel')->where('source_id', $first)->sum('amount'), 0.001);
        $this->as()->patchJson("/api/v1/erp/transport-fuel/{$first}", ['litres' => 11])->assertOk();
        $this->assertEqualsWithDelta(1320, (float) DB::table('acc_ledger_postings')->where('source_type', 'tms_fuel')->where('source_id', $first)->sum('amount'), 0.001);
        $this->assertSame(3, DB::table('acc_vouchers')->count());

        // A fine the company pays posts on its own source — not set up here, so nothing.
        $this->as()->postJson('/api/v1/erp/transport-fines', ['case_no' => 'DMP-1', 'vehicle_id' => $this->sedan, 'case_date' => '2026-11-26', 'reason' => 'Parking', 'amount' => 500, 'status' => 'PAID'])->assertCreated();
        $this->assertSame(3, DB::table('acc_vouchers')->count());
    }

    public function test_a_company_drivers_pay_and_fines_go_to_payroll(): void
    {
        $employee = $this->employee('E-7001', 'Abul Kashem');
        $driver = $this->as()->postJson('/api/v1/erp/transport-drivers', ['driver_type' => 'COMPANY', 'employee_id' => $employee, 'licence_class' => 'LIGHT'])->assertCreated()->json('data.id');
        $pay = (string) Str::ulid();
        DB::table('tms_driver_pays')->insert(['id' => $pay, 'company_id' => $this->delta->id, 'driver_id' => $driver, 'month' => '2026-11', 'trips' => 3, 'night_bill' => 600, 'holiday_bill' => 500,
            'total' => 1100, 'status' => 'APPROVED', 'created_at' => now(), 'updated_at' => now()]);
        $fine = $this->as()->postJson('/api/v1/erp/transport-fines', ['case_no' => 'DMP-9', 'vehicle_id' => $this->sedan, 'driver_id' => $driver, 'payer' => 'DRIVER', 'case_date' => '2026-11-10', 'reason' => 'Signal', 'amount' => 300])
            ->assertCreated()->json('data.id');

        // No pay period for the month yet.
        $this->as()->postJson('/api/v1/transport/driver-pay/payroll?month=2026-11')->assertUnprocessable()->assertJsonValidationErrors('month');
        $period = (string) Str::ulid();
        DB::table('hr_pay_periods')->insert(['id' => $period, 'company_id' => $this->delta->id, 'period_no' => 'NOV-2026', 'period_type' => 'MONTHLY',
            'fiscal_year_id' => DB::table('acc_fiscal_years')->where('company_id', $this->delta->id)->where('name', 'FY2026-27')->value('id'),
            'month' => 11, 'start_date' => '2026-11-01', 'end_date' => '2026-11-30', 'pay_date' => '2026-12-07', 'created_at' => now(), 'updated_at' => now()]);

        $this->as()->postJson('/api/v1/transport/driver-pay/payroll?month=2026-11')->assertOk()
            ->assertJsonPath('data.sent.period', 'NOV-2026')->assertJsonPath('data.sent.pays', 1)->assertJsonPath('data.sent.fines', 1)
            ->assertJsonPath('data.sent.allowance', 1100)->assertJsonPath('data.sent.deduction', 300);
        $this->assertSame(2, DB::table('hr_allowances')->where('employee_id', $employee)->count());
        $this->assertSame('PAID', DB::table('tms_fines')->where('id', $fine)->value('status'));
        $this->assertNotNull(DB::table('tms_driver_pays')->where('id', $pay)->value('payroll_sent_at'));

        // Sent again after a correction: replaced, not added.
        DB::table('tms_driver_pays')->where('id', $pay)->update(['night_bill' => 900, 'total' => 1400]);
        $this->as()->postJson('/api/v1/transport/driver-pay/payroll?month=2026-11')->assertOk()->assertJsonPath('data.sent.allowance', 1400);
        $this->assertSame(2, DB::table('hr_allowances')->where('employee_id', $employee)->count());
        $this->assertSame(1, DB::table('hr_deductions')->where('employee_id', $employee)->count());

        // Salary processing reads them for the employee, who has no login.
        $lines = (new SalaryBook($this->delta->id))->periodLines($period, DB::table('hr_employees')->where('id', $employee)->get());
        $this->assertEqualsWithDelta(1400, array_sum(array_column($lines[$employee]['ALLOWANCE'], 1)), 0.001);
        $this->assertSame('Traffic Fine', $lines[$employee]['DEDUCTION'][0][0]);
    }

    public function test_the_cost_report_counts_depreciation_and_a_disposed_vehicle_leaves_the_lists(): void
    {
        $this->as()->postJson('/api/v1/erp/transport-fuel', ['vehicle_id' => $this->sedan, 'filled_at' => '2026-11-20T09:00', 'odometer_km' => 1000, 'litres' => 10, 'unit_price' => 120])->assertCreated();
        $this->as()->postJson('/api/v1/erp/transport-papers', ['vehicle_id' => $this->sedan, 'paper_type' => 'TAX_TOKEN', 'issue_date' => '2026-11-05', 'expiry_date' => '2027-11-04', 'cost' => 8000])->assertCreated();

        $report = $this->as()->getJson('/api/v1/transport/reports/costs?from=2026-11-01&to=2026-11-30')->assertOk()->json('data');
        $row = collect($report['rows'])->firstWhere('reg_no', 'DM-GA-11-0001');
        $this->assertEqualsWithDelta(1200, $row['fuel'], 0.001);
        $this->assertEqualsWithDelta(8000, $row['papers'], 0.001);
        // 200,000 a year for 30 days.
        $this->assertEqualsWithDelta(round(200000 * 30 / 365, 2), $row['depreciation'], 0.01);
        $this->as()->getJson('/api/v1/transport/reports/costs?from=2026-10-01&to=2026-11-30&by=month')->assertOk()->assertJsonCount(2, 'data.rows')->assertJsonPath('data.rows.1.month', '2026-11');
        $this->as()->getJson('/api/v1/transport/reports/fuel?from=2026-11-01&to=2026-11-30')->assertOk()->assertJsonCount(1, 'data.rows');
        $this->as()->getJson('/api/v1/transport/reports/drivers')->assertOk();
        $this->as()->getJson('/api/v1/transport/reports/departments')->assertOk();
        $this->as()->getJson('/api/v1/transport/dashboard')->assertOk()->assertJsonPath('data.fleet.vehicles', 1)->assertJsonPath('data.fleet.available', 1);

        // Another company's vehicle never shows here.
        $other = TenantFixture::company('Other Ltd', 'OTH');
        DB::table('tms_vehicles')->insert(['id' => (string) Str::ulid(), 'company_id' => $other->id, 'reg_no' => 'DM-XX-99-9999', 'name' => 'Theirs', 'category' => 'SEDAN', 'ownership' => 'OWN',
            'status' => 'AVAILABLE', 'fine_payer' => 'COMPANY', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull(collect($this->as()->getJson('/api/v1/transport/reports/costs')->json('data.rows'))->firstWhere('reg_no', 'DM-XX-99-9999'));
        $this->as()->getJson('/api/v1/transport/schedule')->assertOk()->assertJsonCount(1, 'data.vehicles');

        // Sold: the day and how are needed; then it is gone from the pick lists.
        $this->as()->patchJson("/api/v1/erp/transport-vehicles/{$this->sedan}", ['status' => 'DISPOSED'])->assertUnprocessable()->assertJsonValidationErrors('disposed_on');
        $this->as()->patchJson("/api/v1/erp/transport-vehicles/{$this->sedan}", ['status' => 'DISPOSED', 'disposed_on' => '2026-11-30', 'disposal_kind' => 'SOLD', 'disposal_value' => 900000])->assertOk();
        $this->as()->getJson('/api/v1/transport/options')->assertOk()->assertJsonCount(0, 'data.vehicles');
        $this->as()->getJson('/api/v1/transport/dashboard')->assertOk()->assertJsonPath('data.fleet.vehicles', 0);
    }

    private function employee(string $code, string $name): string
    {
        DB::table('hr_gazettes')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->delta->id, 'name' => 'RMG 2023', 'effective_date' => '2023-12-01', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('hr_employment_types')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->delta->id, 'name' => 'Staff', 'name_bn' => 'স্টাফ', 'short_name' => 'STF', 'created_at' => now(), 'updated_at' => now()]);
        $id = strtolower((string) Str::ulid());
        DB::table('hr_employees')->insert(['id' => $id, 'company_id' => $this->delta->id, 'employee_code' => $code, 'card_no' => 'C'.$code, 'name' => $name, 'mobile' => '01755511898',
            'status' => 'ACTIVE', 'active' => true, 'joining_date' => '2026-01-01', 'gazette_id' => DB::table('hr_gazettes')->value('id'),
            'employment_type_id' => DB::table('hr_employment_types')->value('id'), 'gross_a' => 1, 'gross_b' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function as(): static
    {
        return $this->withToken(app(IssueApiToken::class)->forUser($this->owner, $this->delta->id, 'Test token')['plain']);
    }
}
