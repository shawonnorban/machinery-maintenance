<?php

declare(strict_types=1);

namespace Tests\Feature\Transport;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Support\LicensedModules;
use App\Modules\Tenancy\Models\Company;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\TenantFixture;
use Tests\TestCase;

/**
 * Transport step 3 (AnnotechERP 39): costs. Fuel fills give the km a litre
 * since the last fill, flagged below the vehicle's norm; a maintenance job
 * takes the vehicle out of service until it is closed with its bill (the
 * plan's "last done" moves on, the bill joins the bills report); a traffic
 * fine goes to the party fixed on the vehicle and a vendor's comes off his
 * monthly bill; the rental bill follows the contract's billing type and the
 * daily duties; a driver's month adds up his trips and days, is approved and
 * paid.
 */
class TransportCostsTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private Company $delta;

    private User $owner;

    private string $sedan;

    private string $hiace;

    private string $vendor;

    private string $rentalDriver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
        LicensedModules::forget();
        $this->delta = TenantFixture::company('Delta Apparels Ltd', 'DAL');
        TenantFixture::factory($this->delta, 'Norban Comtex Ltd', 'NCL');
        TenantFixture::actingAsTenant($this->delta);
        $this->owner = TenantFixture::user($this->delta, 'COMPANY_OWNER', 'owner@delta.test');
        DB::table('company_modules')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->delta->id, 'module_code' => 'TRANSPORT', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        LicensedModules::forget();

        $this->vendor = $this->as()->postJson('/api/v1/erp/transport-vendors', ['name' => 'Rahman Rent-A-Car'])->json('data.id');
        $this->rentalDriver = $this->as()->postJson('/api/v1/erp/transport-drivers', ['driver_type' => 'RENTAL', 'vendor_id' => $this->vendor, 'name' => 'Jalal Uddin'])->json('data.id');
        $this->sedan = $this->as()->postJson('/api/v1/erp/transport-vehicles', ['reg_no' => 'DM-GA-11-0001', 'name' => 'Toyota Axio', 'category' => 'SEDAN', 'seats' => 4, 'odometer_km' => 1000, 'km_per_litre_norm' => 10])->json('data.id');
        $this->hiace = $this->as()->postJson('/api/v1/erp/transport-vehicles', ['reg_no' => 'DM-CHA-15-7788', 'name' => 'Hiace', 'category' => 'MICROBUS', 'seats' => 12, 'ownership' => 'RENTAL',
            'vendor_id' => $this->vendor, 'driver_id' => $this->rentalDriver, 'fine_payer' => 'VENDOR', 'odometer_km' => 5000])->json('data.id');
        $base = ['effective_from' => '2026-01-01', 'duty_start' => '08:00', 'night_bill_after' => '22:00', 'night_bill_amount' => 300, 'holiday_duty_amount' => 500, 'ot_rate' => 60];
        $this->as()->postJson('/api/v1/erp/transport-settings', ['driver_type' => 'RENTAL', 'duty_end' => '18:00'] + $base)->assertCreated();
    }

    public function test_fuel_gives_the_km_a_litre_and_flags_a_low_fill(): void
    {
        $this->as()->postJson('/api/v1/erp/transport-fuel', ['vehicle_id' => $this->sedan, 'filled_at' => '2026-12-01T09:00', 'odometer_km' => 1000, 'litres' => 30, 'unit_price' => 125])
            ->assertCreated()->assertJsonPath('data.amount', '3750.00')->assertJsonPath('data.km_per_litre', null)->assertJsonPath('data.filled_at', '2026-12-01T09:00');
        $this->as()->postJson('/api/v1/erp/transport-fuel', ['vehicle_id' => $this->sedan, 'filled_at' => '2026-12-05T09:00', 'odometer_km' => 990, 'litres' => 30, 'unit_price' => 125])
            ->assertUnprocessable()->assertJsonValidationErrors('odometer_km');
        $this->as()->postJson('/api/v1/erp/transport-fuel', ['vehicle_id' => $this->sedan, 'filled_at' => '2026-12-05T09:00', 'odometer_km' => 1360, 'litres' => 30, 'unit_price' => 125])
            ->assertCreated()->assertJsonPath('data.km_since', 360)->assertJsonPath('data.km_per_litre', '12.00')->assertJsonPath('data.low', false);
        // 240 km on 30 litres = 8 a litre, below the norm of 10.
        $this->as()->postJson('/api/v1/erp/transport-fuel', ['vehicle_id' => $this->sedan, 'filled_at' => '2026-12-09T09:00', 'odometer_km' => 1600, 'litres' => 30, 'unit_price' => 125])
            ->assertCreated()->assertJsonPath('data.km_per_litre', '8.00')->assertJsonPath('data.low', true);
        $this->assertSame(1600, (int) DB::table('tms_vehicles')->where('id', $this->sedan)->value('odometer_km'));
    }

    public function test_a_maintenance_job_takes_the_vehicle_out_of_service_till_its_bill(): void
    {
        $this->as()->postJson('/api/v1/erp/transport-service-plans', ['vehicle_id' => $this->sedan, 'name' => 'Engine oil'])->assertUnprocessable()->assertJsonValidationErrors('every_km');
        $plan = $this->as()->postJson('/api/v1/erp/transport-service-plans', ['vehicle_id' => $this->sedan, 'name' => 'Engine oil', 'every_km' => 5000, 'last_km' => -1])->assertUnprocessable();
        $plan = $this->as()->postJson('/api/v1/erp/transport-service-plans', ['vehicle_id' => $this->sedan, 'name' => 'Engine oil', 'every_km' => 5000, 'last_km' => 0, 'last_on' => '2026-01-01'])
            ->assertCreated()->assertJsonPath('data.next_km', 5000)->assertJsonPath('data.state', 'OK')->json('data.id');
        $this->as()->patchJson("/api/v1/erp/transport-vehicles/{$this->sedan}", ['odometer_km' => 4800])->assertOk();
        $this->as()->getJson("/api/v1/erp/transport-service-plans/{$plan}")->assertJsonPath('data.state', 'DUE');

        $job = $this->as()->postJson('/api/v1/transport/maintenance', ['vehicle_id' => $this->sedan, 'kind' => 'PREVENTIVE', 'service_plan_id' => $plan, 'problem' => 'Engine oil change', 'odometer_km' => 4800])
            ->assertCreated()->assertJsonPath('data.status', 'OPEN')->json('data.job_no');
        $this->assertMatchesRegularExpression('/^MT-\d{4}-0001$/', $job);
        $this->assertSame('MAINTENANCE', DB::table('tms_vehicles')->where('id', $this->sedan)->value('status'));
        // No trip for a vehicle in maintenance.
        $no = $this->as()->postJson('/api/v1/transport/requests', ['from_place' => 'Mirpur 12', 'to_place' => 'NCL', 'trip_kind' => 'ONE_WAY',
            'depart_date' => CarbonImmutable::now('Asia/Dhaka')->addDays(3)->toDateString(), 'depart_time' => '09:00', 'purpose' => 'Meeting'])->json('data.request_no');
        $driver = $this->as()->postJson('/api/v1/erp/transport-drivers', ['driver_type' => 'RENTAL', 'vendor_id' => $this->vendor, 'name' => 'Spare'])->json('data.id');
        $this->as()->postJson('/api/v1/transport/trips', ['request_nos' => [$no], 'vehicle_id' => $this->sedan, 'driver_id' => $driver])->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
        // The open job is no bill yet.
        $this->as()->getJson('/api/v1/transport/maintenance-bills/summary?by=reg_no')->assertJsonPath('data.summary.bills', 0);

        // The workshop is picked from the list, never typed.
        $workshop = $this->as()->postJson('/api/v1/erp/transport-workshops', ['name' => '  N.Islam   Automobiles '])->assertCreated()->assertJsonPath('data.code', 'WS-001')->assertJsonPath('data.name', 'N.Islam Automobiles')->json('data.id');
        $this->as()->postJson('/api/v1/erp/transport-workshops', ['name' => 'n.islam automobiles'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->as()->postJson("/api/v1/transport/maintenance/{$job}/close", ['bill_no' => '1234', 'bill_date' => '2026-12-03', 'workshop_name' => 'Typed Name', 'lines' => [['item_name' => 'x', 'amount' => 1]]])
            ->assertUnprocessable()->assertJsonValidationErrors('workshop_id');
        $this->as()->postJson("/api/v1/transport/maintenance/{$job}/close", ['bill_no' => '1234', 'bill_date' => '2026-12-03', 'workshop_id' => $workshop, 'lines' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('lines');
        $this->as()->postJson("/api/v1/transport/maintenance/{$job}/close", ['bill_no' => '1234', 'bill_date' => '2026-12-03', 'workshop_id' => $workshop, 'odometer_km' => 4810,
            'closed_at' => '2026-12-03T17:00', 'lines' => [['item_name' => 'Engine oil', 'quantity' => 4, 'unit' => 'LTR', 'amount' => 3200], ['item_name' => 'Oil filter', 'quantity' => 1, 'unit' => 'PCS', 'amount' => 900]]])
            ->assertOk()->assertJsonPath('data.status', 'CLOSED')->assertJsonPath('data.total_amount', '4100.00')->assertJsonCount(2, 'data.lines');
        $this->assertSame('AVAILABLE', DB::table('tms_vehicles')->where('id', $this->sedan)->value('status'));
        $this->as()->getJson("/api/v1/erp/transport-service-plans/{$plan}")->assertJsonPath('data.last_km', 4810)->assertJsonPath('data.last_on', '2026-12-03')->assertJsonPath('data.state', 'OK');
        $this->as()->getJson('/api/v1/transport/maintenance-bills/summary?by=workshop')->assertJsonPath('data.rows.0.key', 'N.Islam Automobiles')->assertJsonPath('data.rows.0.amount', '4100.00');
        // The vehicle's statement, as Transport's workbook lays it out: by month, the bill with its lines, Sub Total, Grand Total.
        $reg = (string) DB::table('tms_vehicles')->where('id', $this->sedan)->value('reg_no');
        $this->as()->getJson('/api/v1/transport/maintenance-bills/statement?vehicle='.urlencode($reg))->assertOk()
            ->assertJsonPath('data.reg_no', $reg)->assertJsonPath('data.total', 4100)->assertJsonPath('data.months.0.label', 'December-2026')
            ->assertJsonPath('data.months.0.bills.0.bill_no', '1234')->assertJsonPath('data.months.0.bills.0.workshop', 'N.Islam Automobiles')
            ->assertJsonPath('data.months.0.bills.0.lines.0.item', 'Engine oil')->assertJsonPath('data.months.0.bills.0.lines.0.unit', 'LTR')->assertJsonPath('data.months.0.subtotal', 4100);
        $this->as()->getJson('/api/v1/transport/maintenance-bills/statement?vehicle='.urlencode($reg).'&from=2027-01-01')->assertOk()->assertJsonPath('data', null);
        // The dropdowns (year, bill no, workshop, item), each taking several.
        $this->as()->getJson('/api/v1/transport/maintenance-bills/filters')->assertOk()->assertJsonPath('data.years', [2026])->assertJsonPath('data.bill_nos', ['1234'])
            ->assertJsonPath('data.workshops', ['N.Islam Automobiles'])->assertJsonPath('data.items', ['Engine oil', 'Oil filter']);
        $this->as()->getJson('/api/v1/transport/maintenance-bills/statement?vehicle='.urlencode($reg).'&years[]=2025&years[]=2026&items[]=Oil%20filter&workshops[]=N.Islam%20Automobiles')
            ->assertOk()->assertJsonPath('data.bills', 1);
        $this->as()->getJson('/api/v1/transport/maintenance-bills/summary?by=reg_no&bill_nos[]=999')->assertJsonPath('data.summary.bills', 0);

        // Posting (2026-12-03): posting = handing the bill to Accounts, on a posting list; taken back only with a reason.
        $billId = (string) DB::table('tms_maintenance_bills')->where('job_no', $job)->value('id');
        $this->as()->getJson('/api/v1/transport/maintenance-bills/statement?vehicle='.urlencode($reg))->assertJsonPath('data.months.0.bills.0.posting.status', 'NONE')
            ->assertJsonPath('data.posting.none', 4100);
        $manager = app(IssueApiToken::class)->forUser(TenantFixture::user($this->delta, 'FACTORY_MANAGER', 'fm.post@delta.test'), $this->delta->id, 'Test token')['plain'];
        $this->withToken($manager)->postJson('/api/v1/transport/maintenance-bills/post', ['bill_ids' => [$billId], 'posted_on' => '2026-12-03'])->assertForbidden();
        $list = $this->as()->postJson('/api/v1/transport/maintenance-bills/post', ['bill_ids' => [$billId], 'posted_on' => '2026-12-03', 'note' => 'December file'])->assertCreated()
            ->assertJsonPath('data.bills.0.bill_no', '1234')->assertJsonPath('data.amount', '4100')->json('data.posting_no');
        $this->assertMatchesRegularExpression('/^POST-\d{4}-0001$/', $list);
        $this->as()->postJson('/api/v1/transport/maintenance-bills/post', ['bill_ids' => [$billId], 'posted_on' => '2026-12-03'])->assertUnprocessable()->assertJsonValidationErrors('bill_ids');
        $this->as()->getJson('/api/v1/transport/maintenance-bills/statement?vehicle='.urlencode($reg))->assertJsonPath('data.months.0.bills.0.posting.status', 'POSTED')
            ->assertJsonPath('data.months.0.bills.0.posting.posting_no', $list)->assertJsonPath('data.posting.posted', 4100);
        $this->as()->getJson('/api/v1/transport/maintenance-bills/summary?by=reg_no&posting[]=NONE')->assertJsonPath('data.summary.bills', 0);
        $this->as()->getJson('/api/v1/transport/maintenance-bills/postings')->assertJsonPath('data.0.posting_no', $list)->assertJsonPath('data.0.bills', 1);
        $this->as()->getJson("/api/v1/transport/maintenance-bills/postings/{$list}")->assertOk()->assertJsonPath('data.note', 'December file');
        $this->as()->postJson("/api/v1/transport/maintenance-bills/{$billId}/undo", [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->as()->postJson("/api/v1/transport/maintenance-bills/{$billId}/undo", ['reason' => 'Wrong bill handed over'])->assertOk()->assertJsonPath('data.status', 'NONE');
        $this->as()->postJson("/api/v1/transport/maintenance-bills/{$billId}/undo", ['reason' => 'again'])->assertUnprocessable();
        $this->as()->getJson("/api/v1/transport/maintenance-bills/{$billId}/posting")->assertOk()->assertJsonCount(2, 'data.rows')
            ->assertJsonPath('data.rows.0.action', 'POSTED_UNDONE')->assertJsonPath('data.rows.1.action', 'POSTED');
        // Corrections (2026-12-03): a bill not posted is corrected with the reason, every change logged; once posted it is locked.
        $fix = ['reason' => 'Oil was 5 litres', 'bill_no' => '1234', 'bill_date' => '2026-12-03', 'workshop_id' => $workshop,
            'lines' => [['item_name' => 'Engine oil', 'quantity' => 5, 'unit' => 'LTR', 'amount' => 4000], ['item_name' => 'Oil filter', 'quantity' => 1, 'unit' => 'PCS', 'amount' => 900]]];
        $this->as()->patchJson("/api/v1/transport/maintenance-bills/{$billId}", array_merge($fix, ['reason' => '']))->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->as()->patchJson("/api/v1/transport/maintenance-bills/{$billId}", $fix)->assertOk()->assertJsonPath('data.total_amount', '4900.00');
        $this->as()->getJson('/api/v1/transport/maintenance-bills/statement?vehicle='.urlencode($reg))->assertJsonPath('data.total', 4900)->assertJsonPath('data.months.0.bills.0.lines.0.qty', 5);
        $log = $this->as()->getJson("/api/v1/transport/corrections/BILL/{$billId}")->assertOk()->assertJsonPath('data.0.action', 'EDIT')->assertJsonPath('data.0.reason', 'Oil was 5 litres')->json('data.0.changes');
        $this->assertSame(['4100', '4900'], $log['total_amount']);
        $this->as()->postJson('/api/v1/transport/maintenance-bills/post', ['bill_ids' => [$billId], 'posted_on' => '2026-12-03'])->assertCreated();
        $this->as()->patchJson("/api/v1/transport/maintenance-bills/{$billId}", $fix)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->as()->postJson("/api/v1/transport/maintenance-bills/{$billId}/cancel", ['reason' => 'x'])->assertUnprocessable();
        $this->as()->postJson("/api/v1/transport/maintenance-bills/{$billId}/undo", ['reason' => 'Correct it first'])->assertOk();
        // An open job is corrected or cancelled; the vehicle comes back into service.
        $other = $this->as()->postJson('/api/v1/transport/maintenance', ['vehicle_id' => $this->sedan, 'kind' => 'BREAKDOWN', 'problem' => 'Noise'])->assertCreated()->json('data.job_no');
        $this->as()->patchJson("/api/v1/transport/maintenance/{$other}", ['reason' => 'Wrong kind', 'kind' => 'OTHER', 'problem' => 'AC noise'])->assertOk();
        $this->assertSame('OTHER', DB::table('tms_maintenance_bills')->where('job_no', $other)->value('kind'));
        $this->as()->postJson("/api/v1/transport/maintenance/{$other}/cancel", ['reason' => 'Opened by mistake'])->assertOk()->assertJsonPath('data.status', 'VOID');
        $this->assertSame('AVAILABLE', DB::table('tms_vehicles')->where('id', $this->sedan)->value('status'));
        $this->as()->getJson("/api/v1/transport/maintenance/{$other}")->assertJsonPath('data.status', 'VOID');
        // An old bill is posted with its day put in by hand.
        $this->as()->postJson('/api/v1/transport/maintenance-bills/post', ['bill_ids' => [$billId], 'posted_on' => '2025-06-30'])->assertCreated();
        $book = $this->as()->get('/api/v1/transport/maintenance-bills/export?vehicle='.urlencode($reg));
        $book->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $path = tempnam(sys_get_temp_dir(), 'vm').'.xlsx';
        file_put_contents($path, $book->streamedContent());
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet();
        $this->assertSame('Month Of : December-2026', $sheet->getCell('A4')->getValue());
        $this->assertSame('1234', (string) $sheet->getCell('A5')->getValue());
        $this->assertSame('Sub Total', $sheet->getCell('A7')->getValue());
        $this->assertSame('=SUM(G5:G6)', $sheet->getCell('G7')->getValue());
        $this->assertTrue(isset($sheet->getMergeCells()['A5:A6']));
        @unlink($path);
        $this->as()->postJson("/api/v1/transport/maintenance/{$job}/close", ['bill_no' => '1', 'bill_date' => '2026-12-03', 'workshop_id' => $workshop, 'lines' => [['item_name' => 'x', 'amount' => 1]]])->assertUnprocessable();

        // A name written another way is merged into the right workshop: its bills move and take the name.
        $variant = $this->as()->postJson('/api/v1/erp/transport-workshops', ['name' => 'N Islam Auto'])->json('data.id');
        DB::table('tms_maintenance_bills')->where('job_no', $job)->update(['workshop_id' => $variant, 'workshop_name' => 'N Islam Auto']);
        $this->as()->postJson("/api/v1/transport/workshops/{$variant}/merge", ['into' => $variant])->assertUnprocessable()->assertJsonValidationErrors('into');
        $this->as()->postJson("/api/v1/transport/workshops/{$variant}/merge", ['into' => $workshop])->assertOk()->assertJsonPath('data.moved', 1);
        $this->assertSame('N.Islam Automobiles', DB::table('tms_maintenance_bills')->where('job_no', $job)->value('workshop_name'));
        $this->assertNull(DB::table('tms_workshops')->where('id', $variant)->value('id'));
        $this->as()->getJson("/api/v1/erp/transport-workshops/{$workshop}")->assertJsonPath('data.bills', 1);
    }

    public function test_the_rental_bill_follows_the_contract_and_takes_off_the_vendors_fines(): void
    {
        $day = CarbonImmutable::now('Asia/Dhaka')->addMonthNoOverflow()->startOfMonth()->next(CarbonInterface::WEDNESDAY);
        $month = $day->format('Y-m');
        // Two days on duty: 180 + 220 km.
        $this->duty($day->toDateString(), 5000, 5180);
        $this->duty($day->addDay()->toDateString(), 5180, 5400);
        $contract = $this->as()->postJson('/api/v1/erp/transport-contracts', ['vendor_id' => $this->vendor, 'vehicle_id' => $this->hiace, 'billing_type' => 'MONTHLY', 'monthly_amount' => 60000,
            'km_limit' => 300, 'extra_km_rate' => 20, 'start_date' => $day->startOfMonth()->toDateString()])->json('data.id');
        // A fine of the vehicle: its vendor pays (fixed on the vehicle).
        $this->as()->postJson('/api/v1/erp/transport-fines', ['case_no' => 'DMP-778899', 'vehicle_id' => $this->hiace, 'case_date' => $day->toDateString(), 'reason' => 'Wrong parking', 'amount' => 1000])
            ->assertCreated()->assertJsonPath('data.payer', 'VENDOR')->assertJsonPath('data.driver', 'Jalal Uddin');
        $this->as()->postJson('/api/v1/erp/transport-fines', ['case_no' => 'DMP-778899', 'vehicle_id' => $this->hiace, 'case_date' => $day->toDateString(), 'reason' => 'x', 'amount' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('case_no');

        $bill = $this->as()->postJson("/api/v1/transport/rental-bills/generate?month={$month}")->assertOk()->assertJsonPath('data.made', 1)->json('data.rows.0');
        $this->assertSame(2, $bill['days']);
        $this->assertSame(400, $bill['km']);
        $this->assertSame('60000.00', $bill['base_amount']);
        $this->assertSame(100, $bill['extra_km']);
        $this->assertSame('2000.00', $bill['extra_amount']);
        $this->assertSame('1000.00', $bill['fines']);
        $this->assertSame('61000.00', $bill['total']);
        $this->assertMatchesRegularExpression('/^RB-\d{4}-0001$/', $bill['bill_no']);
        $this->as()->patchJson("/api/v1/transport/rental-bills/{$bill['bill_no']}", ['vendor_bill_no' => 'RAC-55', 'vendor_amount' => 62000])->assertOk()->assertJsonPath('data.difference', 1000);

        // Approved, it stands when worked out again; paid, the vendor's fine is settled.
        $this->as()->postJson("/api/v1/transport/rental-bills/{$bill['bill_no']}/pay")->assertUnprocessable();
        $this->as()->postJson("/api/v1/transport/rental-bills/{$bill['bill_no']}/approve")->assertOk()->assertJsonPath('data.status', 'APPROVED');
        $this->duty($day->addDays(2)->toDateString(), 5400, 5500);
        $this->as()->postJson("/api/v1/transport/rental-bills/generate?month={$month}")->assertJsonPath('data.made', 0)->assertJsonPath('data.rows.0.km', 400);
        $this->as()->postJson("/api/v1/transport/rental-bills/{$bill['bill_no']}/pay", ['paid_on' => $day->addDays(5)->toDateString()])->assertOk()->assertJsonPath('data.status', 'PAID');
        $this->assertSame('PAID', DB::table('tms_fines')->where('case_no', 'DMP-778899')->value('status'));
        // Taken back (2026-12-03): Paid → Approved (the vendor's fine unpaid again) → Draft.
        $this->as()->postJson("/api/v1/transport/rental-bills/{$bill['bill_no']}/reopen", ['reason' => 'Payment not made yet'])->assertOk()->assertJsonPath('data.status', 'APPROVED');
        $this->assertSame('UNPAID', DB::table('tms_fines')->where('case_no', 'DMP-778899')->value('status'));
        $this->as()->postJson("/api/v1/transport/rental-bills/{$bill['bill_no']}/reopen", ['reason' => 'Days to check'])->assertOk()->assertJsonPath('data.status', 'DRAFT');
        $this->as()->postJson("/api/v1/transport/rental-bills/{$bill['bill_no']}/reopen", ['reason' => 'again'])->assertUnprocessable();
        $this->as()->postJson("/api/v1/transport/rental-bills/{$bill['bill_no']}/approve")->assertOk();
        $this->as()->postJson("/api/v1/transport/rental-bills/{$bill['bill_no']}/pay", ['paid_on' => $day->addDays(5)->toDateString()])->assertOk();

        // By km, a second contract of another month: km × rate.
        $this->as()->patchJson("/api/v1/erp/transport-contracts/{$contract}", ['billing_type' => 'KM', 'rate' => 25])->assertOk();
    }

    public function test_a_drivers_month_adds_up_is_approved_and_paid(): void
    {
        $day = CarbonImmutable::now('Asia/Dhaka')->addMonthNoOverflow()->startOfMonth()->next(CarbonInterface::WEDNESDAY);
        // 07:00–19:00 against duty 08:00–18:00: one hour of OT (after 18:00) at 60, twice.
        $this->duty($day->toDateString(), 5000, 5100, '07:00', '19:00');
        $this->duty($day->addDay()->toDateString(), 5100, 5200, '07:00', '19:00');
        $month = $day->format('Y-m');
        $pay = $this->as()->postJson("/api/v1/transport/driver-pay/generate?month={$month}")->assertOk()->assertJsonPath('data.made', 1)->json('data.rows.0');
        $this->assertSame('Jalal Uddin', $pay['driver']);
        $this->assertSame(2, $pay['duties']);
        $this->assertSame('120.00', $pay['ot_amount']);
        $this->assertSame('120.00', $pay['total']);

        $this->as()->postJson("/api/v1/transport/driver-pay/{$pay['id']}/pay", ['payment_method' => 'BKASH'])->assertUnprocessable();
        $this->as()->postJson("/api/v1/transport/driver-pay/{$pay['id']}/approve")->assertOk()->assertJsonPath('data.status', 'APPROVED');
        $this->as()->postJson("/api/v1/transport/driver-pay/{$pay['id']}/pay", [])->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        $this->as()->postJson("/api/v1/transport/driver-pay/{$pay['id']}/pay", ['payment_method' => 'BKASH', 'payment_ref' => 'TX99'])->assertOk()
            ->assertJsonPath('data.status', 'PAID')->assertJsonPath('data.payment_method', 'BKASH');

        // Corrections: a day of an approved month is locked; the approval and the payment are taken back first, then the day corrected.
        $dutyId = (string) DB::table('tms_duties')->whereDate('duty_date', $day->toDateString())->value('id');
        $correct = ['reason' => 'He left at 20:00', 'started_at' => $day->toDateString().'T07:00', 'ended_at' => $day->toDateString().'T20:00', 'start_km' => 5000, 'end_km' => 5100];
        $this->as()->patchJson("/api/v1/transport/duties/{$dutyId}/correct", $correct)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->as()->postJson("/api/v1/transport/driver-pay/{$pay['id']}/reopen", ['reason' => 'Paid by mistake'])->assertOk()->assertJsonPath('data.status', 'APPROVED');
        $this->as()->postJson("/api/v1/transport/driver-pay/{$pay['id']}/reopen", ['reason' => 'A day is wrong'])->assertOk()->assertJsonPath('data.status', 'DRAFT');
        $this->as()->patchJson("/api/v1/transport/duties/{$dutyId}/correct", $correct)->assertOk()->assertJsonPath('data.pay_total', '120.00')->assertJsonPath('data.regenerate', true);
        $this->as()->postJson("/api/v1/transport/driver-pay/generate?month={$month}")->assertOk()->assertJsonPath('data.rows.0.total', '180.00');
        $this->as()->getJson("/api/v1/transport/corrections/DUTY/{$dutyId}")->assertJsonPath('data.0.changes.ended_at.1', $day->toDateString().'T20:00');
        $this->as()->getJson("/api/v1/transport/corrections/DRIVER_PAY/{$pay['id']}")->assertJsonCount(2, 'data');

        // Only who may approve approves.
        $manager = app(IssueApiToken::class)->forUser(TenantFixture::user($this->delta, 'FACTORY_MANAGER', 'manager@delta.test'), $this->delta->id, 'Test token')['plain'];
        $this->withToken($manager)->getJson("/api/v1/transport/driver-pay?month={$month}")->assertOk();
        $this->withToken($manager)->postJson("/api/v1/transport/driver-pay/generate?month={$month}")->assertForbidden();
    }

    /**
     * Entering, correcting and approving trips apart (user, 2026-12-03): the HR
     * Executive sees every bill and enters; the HR Head also corrects and
     * approves trips.
     */
    public function test_entry_correction_and_trip_approval_are_apart(): void
    {
        $ncl = (string) DB::table('factories')->where('company_id', $this->delta->id)->where('code', 'NCL')->value('id');
        $token = fn (string $role, string $email) => app(IssueApiToken::class)->forUser(TenantFixture::user($this->delta, $role, $email, $ncl), $this->delta->id, 'Test token')['plain'];
        $exec = $token('HR_EXECUTIVE', 'arif.khan@delta.test');
        $head = $token('HR_HEAD', 'fkarim@delta.test');

        // The Executive sees and enters…
        $this->withToken($exec)->getJson('/api/v1/transport/maintenance-bills/summary?by=reg_no')->assertOk()->assertJsonPath('data.can.post', true)->assertJsonPath('data.can.edit', false);
        $job = $this->withToken($exec)->postJson('/api/v1/transport/maintenance', ['vehicle_id' => $this->sedan, 'kind' => 'BREAKDOWN', 'problem' => 'Brake noise'])->assertCreated()->json('data.job_no');
        $this->withToken($exec)->postJson('/api/v1/erp/transport-vendors', ['name' => 'Karim Rent-A-Car'])->assertCreated();
        // …but does not correct, nor approve a trip.
        $this->withToken($exec)->patchJson("/api/v1/transport/maintenance/{$job}", ['reason' => 'x', 'kind' => 'OTHER', 'problem' => 'y'])->assertForbidden();
        $this->withToken($exec)->patchJson("/api/v1/erp/transport-vehicles/{$this->sedan}", ['reg_no' => 'DM-GA-11-0001', 'name' => 'Toyota Axio X', 'category' => 'SEDAN'])->assertForbidden();
        $no = $this->withToken($exec)->postJson('/api/v1/transport/requests', ['from_place' => 'Mirpur', 'to_place' => 'NCL', 'trip_kind' => 'ONE_WAY',
            'depart_date' => CarbonImmutable::now('Asia/Dhaka')->addDays(2)->toDateString(), 'depart_time' => '09:00', 'purpose' => 'Audit'])->assertCreated()->json('data.request_no');
        $this->withToken($exec)->getJson('/api/v1/transport/requests?scope=all')->assertOk();
        $this->withToken($exec)->postJson('/api/v1/transport/trips', ['request_nos' => [$no], 'vehicle_id' => $this->hiace, 'confirm' => true])->assertForbidden();
        $this->withToken($exec)->postJson("/api/v1/transport/requests/{$no}/reject", ['reason' => 'No'])->assertForbidden();

        // The Head corrects and approves.
        $this->withToken($head)->getJson('/api/v1/transport/maintenance-bills/summary?by=reg_no')->assertJsonPath('data.can.edit', true);
        $this->withToken($head)->patchJson("/api/v1/transport/maintenance/{$job}", ['reason' => 'Wrong kind', 'kind' => 'OTHER', 'problem' => 'Brake noise'])->assertOk();
        $this->withToken($head)->patchJson("/api/v1/erp/transport-vehicles/{$this->sedan}", ['reg_no' => 'DM-GA-11-0001', 'name' => 'Toyota Axio X', 'category' => 'SEDAN', 'seats' => 4])->assertOk();
        $this->withToken($head)->postJson('/api/v1/transport/trips', ['request_nos' => [$no], 'vehicle_id' => $this->hiace, 'confirm' => true])->assertCreated();
    }

    private function duty(string $day, int $from, int $to, string $start = '08:00', string $end = '17:00'): void
    {
        $id = $this->as()->postJson('/api/v1/transport/duties', ['vehicle_id' => $this->hiace, 'km' => $from, 'photo_id' => $this->photo(), 'at' => "{$day}T{$start}"])->assertCreated()->json('data.id');
        $this->as()->postJson("/api/v1/transport/duties/{$id}/end", ['km' => $to, 'photo_id' => $this->photo(), 'at' => "{$day}T{$end}"])->assertOk();
    }

    private function photo(): string
    {
        return $this->as()->post('/api/v1/transport/photos', ['file' => UploadedFile::fake()->createWithContent('odometer.png', base64_decode(self::PNG))], ['Accept' => 'application/json'])
            ->assertCreated()->json('data.id');
    }

    private function as(): static
    {
        return $this->withToken(app(IssueApiToken::class)->forUser($this->owner, $this->delta->id, 'Test token')['plain']);
    }
}
