<?php

declare(strict_types=1);

namespace Tests\Feature\Transport;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Support\LicensedModules;
use App\Modules\Tenancy\Models\Company;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\TenantFixture;
use Tests\TestCase;

/**
 * Transport, the rest of step 3 (AnnotechERP 39, plan §9 #5, #7). An
 * odometer change, once approved, has the vehicle read from the new meter:
 * its reading, its service plans' and tyres' km to go and the fuel check all
 * follow, and a reading from before the change never moves it back. A cash
 * advance is accounted for by ticking the fills paid from it and writing
 * other spending, then settled — a second one while it is open asks first.
 */
class TransportAdvancesTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private Company $delta;

    private User $owner;

    private string $sedan;

    private string $driver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
        LicensedModules::forget();
        $this->delta = TenantFixture::company('Delta Apparels Ltd', 'DAL');
        TenantFixture::actingAsTenant($this->delta);
        $this->owner = TenantFixture::user($this->delta, 'COMPANY_OWNER', 'owner@delta.test');
        DB::table('company_modules')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->delta->id, 'module_code' => 'TRANSPORT', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        LicensedModules::forget();

        $vendor = $this->as()->postJson('/api/v1/erp/transport-vendors', ['name' => 'Rahman Rent-A-Car'])->json('data.id');
        $this->driver = $this->as()->postJson('/api/v1/erp/transport-drivers', ['driver_type' => 'RENTAL', 'vendor_id' => $vendor, 'name' => 'Jalal Uddin'])->json('data.id');
        $this->sedan = $this->as()->postJson('/api/v1/erp/transport-vehicles', ['reg_no' => 'DM-GA-11-0001', 'name' => 'Toyota Axio', 'category' => 'SEDAN', 'seats' => 4,
            'odometer_km' => 1000, 'driver_id' => $this->driver])->json('data.id');
    }

    public function test_an_approved_meter_change_has_the_vehicle_read_from_the_new_meter(): void
    {
        $fill = fn (string $at, int $km) => $this->as()->postJson('/api/v1/erp/transport-fuel', ['vehicle_id' => $this->sedan, 'filled_at' => $at, 'odometer_km' => $km, 'litres' => 10, 'unit_price' => 125]);
        $fill('2026-11-01T09:00', 1000)->assertCreated();
        $fill('2026-11-05T09:00', 1360)->assertCreated();
        $plan = $this->as()->postJson('/api/v1/erp/transport-service-plans', ['vehicle_id' => $this->sedan, 'name' => 'Engine oil', 'every_km' => 5000, 'last_km' => 1350])->json('data.id');
        $tyre = $this->as()->postJson('/api/v1/erp/transport-components', ['vehicle_id' => $this->sedan, 'kind' => 'TYRE', 'fitted_on' => '2026-10-01', 'fitted_km' => 1300, 'replace_after_km' => 40000])->assertCreated()->json('data.id');

        // The old meter cannot end below what it last read; one change waits at a time.
        $this->as()->postJson('/api/v1/transport/meter-changes', ['vehicle_id' => $this->sedan, 'changed_at' => '2026-11-06T09:00', 'old_end_km' => 1300, 'new_start_km' => 100, 'reason' => 'Meter broke'])
            ->assertUnprocessable()->assertJsonValidationErrors('old_end_km');
        $change = $this->as()->postJson('/api/v1/transport/meter-changes', ['vehicle_id' => $this->sedan, 'changed_at' => '2026-11-06T09:00', 'old_end_km' => 1400, 'new_start_km' => 100,
            'reason' => 'Meter broke', 'photo_id' => $this->photo()])->assertCreated()->assertJsonPath('data.status', 'PENDING')->json('data.id');
        $this->as()->postJson('/api/v1/transport/meter-changes', ['vehicle_id' => $this->sedan, 'changed_at' => '2026-11-06T10:00', 'old_end_km' => 1400, 'new_start_km' => 50, 'reason' => 'Again'])
            ->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
        $this->assertSame(1360, (int) DB::table('tms_vehicles')->where('id', $this->sedan)->value('odometer_km'));

        $this->as()->postJson("/api/v1/transport/meter-changes/{$change}/approve")->assertOk()->assertJsonPath('data.status', 'APPROVED');
        $this->as()->postJson("/api/v1/transport/meter-changes/{$change}/approve")->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame(100, (int) DB::table('tms_vehicles')->where('id', $this->sedan)->value('odometer_km'));
        // 50 km were run since the oil and 100 since the tyre on the old meter: still so on the new one.
        $this->as()->getJson("/api/v1/erp/transport-service-plans/{$plan}")->assertJsonPath('data.last_km', 50)->assertJsonPath('data.next_km', 5050);
        $this->assertSame(0, (int) DB::table('tms_vehicle_components')->where('id', $tyre)->value('fitted_km'));

        // The next fill is checked from the new meter: 40 km left on the old one plus 60 on the new = 100 km on 10 litres.
        $fill('2026-11-08T09:00', 90)->assertUnprocessable()->assertJsonValidationErrors('odometer_km');
        $fill('2026-11-08T09:00', 160)->assertCreated()->assertJsonPath('data.km_since', 100)->assertJsonPath('data.km_per_litre', '10.00');
        $this->assertSame(160, (int) DB::table('tms_vehicles')->where('id', $this->sedan)->value('odometer_km'));
        // A fill written late, from before the change, never moves the reading back to the old meter.
        $fill('2026-11-03T09:00', 1200)->assertCreated()->assertJsonPath('data.km_since', 200);
        $this->assertSame(160, (int) DB::table('tms_vehicles')->where('id', $this->sedan)->value('odometer_km'));

        // Turned down with a note.
        $other = $this->as()->postJson('/api/v1/transport/meter-changes', ['vehicle_id' => $this->sedan, 'changed_at' => '2026-11-09T09:00', 'old_end_km' => 170, 'new_start_km' => 0, 'reason' => 'Test'])->json('data.id');
        $this->as()->postJson("/api/v1/transport/meter-changes/{$other}/reject", [])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->as()->postJson("/api/v1/transport/meter-changes/{$other}/reject", ['note' => 'Same meter'])->assertOk()->assertJsonPath('data.status', 'REJECTED');
        $this->assertSame(160, (int) DB::table('tms_vehicles')->where('id', $this->sedan)->value('odometer_km'));
        $this->as()->getJson('/api/v1/transport/meter-changes')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_a_cash_advance_is_accounted_for_and_settled(): void
    {
        $today = CarbonImmutable::now('Asia/Dhaka')->toDateString();
        $first = $this->as()->postJson('/api/v1/transport/advances', ['driver_id' => $this->driver, 'amount' => 5000, 'payment_method' => 'CASH', 'purpose' => 'Chattogram trip'])
            ->assertCreated()->assertJsonPath('data.status', 'OPEN')->assertJsonPath('data.reg_no', 'DM-GA-11-0001')->assertJsonPath('data.balance', '5000.00')->json('data.advance_no');
        $this->assertMatchesRegularExpression('/^ADV-\d{4}-0001$/', $first);
        // A second one while it is open asks first.
        $this->as()->postJson('/api/v1/transport/advances', ['driver_id' => $this->driver, 'amount' => 1000, 'payment_method' => 'BKASH'])->assertUnprocessable()->assertJsonValidationErrors('confirm');
        $this->as()->postJson('/api/v1/transport/advances', ['driver_id' => $this->driver, 'amount' => 1000, 'payment_method' => 'BKASH', 'confirm' => true])->assertCreated();

        // His fill today is offered; ticked, it counts towards the advance.
        $fuel = $this->as()->postJson('/api/v1/erp/transport-fuel', ['vehicle_id' => $this->sedan, 'driver_id' => $this->driver, 'filled_at' => "{$today}T00:30", 'odometer_km' => 1100, 'litres' => 30, 'unit_price' => 125])
            ->assertCreated()->json('data.id');
        $this->as()->getJson("/api/v1/transport/advances/{$first}")->assertOk()->assertJsonCount(1, 'data.candidates.fuel')->assertJsonCount(0, 'data.fuel');
        $this->as()->putJson("/api/v1/transport/advances/{$first}/items", ['fuel_ids' => [$fuel, 'not-his'], 'expense_ids' => []])->assertOk()
            ->assertJsonCount(1, 'data.fuel')->assertJsonCount(0, 'data.candidates.fuel')->assertJsonPath('data.spent', '3750.00');

        // Other spending, never before the advance was given.
        $this->as()->postJson("/api/v1/transport/advances/{$first}/lines", ['spent_on' => '2020-01-01', 'kind' => 'FOOD', 'amount' => 250])->assertUnprocessable()->assertJsonValidationErrors('spent_on');
        $this->as()->postJson("/api/v1/transport/advances/{$first}/lines", ['kind' => 'FOOD', 'amount' => 250, 'note' => 'Lunch', 'receipt_photo_id' => $this->photo()])->assertOk()
            ->assertJsonCount(1, 'data.lines')->assertJsonPath('data.spent', '4000.00')->assertJsonPath('data.balance', '1000.00');

        $this->as()->postJson("/api/v1/transport/advances/{$first}/settle", ['note' => 'Returned 1,000 in cash'])->assertOk()
            ->assertJsonPath('data.status', 'SETTLED')->assertJsonPath('data.spent', '4000.00')->assertJsonPath('data.balance', '1000.00')->assertJsonPath('data.settled_on', $today);
        $this->as()->postJson("/api/v1/transport/advances/{$first}/lines", ['kind' => 'WASH', 'amount' => 100])->assertUnprocessable()->assertJsonValidationErrors('status');
        // A settled advance opened again to correct it (2026-12-03), then settled afresh.
        $this->as()->postJson("/api/v1/transport/advances/{$first}/reopen", ['reason' => 'A receipt was missed'])->assertOk()->assertJsonPath('data.status', 'OPEN');
        $this->as()->postJson("/api/v1/transport/advances/{$first}/lines", ['kind' => 'WASH', 'amount' => 100])->assertOk()->assertJsonPath('data.spent', '4100.00');
        $this->as()->postJson("/api/v1/transport/advances/{$first}/settle", [])->assertOk()->assertJsonPath('data.balance', '900.00');
        $this->as()->postJson("/api/v1/transport/advances/{$first}/reopen", [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assertNotNull(DB::table('tms_fuel_entries')->where('id', $fuel)->value('advance_id'));
        $this->as()->getJson('/api/v1/transport/advances?status=OPEN')->assertOk()->assertJsonCount(1, 'data');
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
