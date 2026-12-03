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
 * The drivers' app, part 1 (AnnotechERP 39, step 4): Transport gives a
 * driver a PIN, which makes him a login of his own holding only the Driver
 * role; he signs in with the Company Code, his driver ID and the PIN, sees
 * today's trips with whom to pick up, changes his PIN, and his token opens
 * nothing but the app — and stops when the app is taken away.
 */
class TransportDriverAppTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private Company $delta;

    private User $owner;

    private string $driver;

    private string $hiace;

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
        $this->driver = $this->as()->postJson('/api/v1/erp/transport-drivers', ['driver_type' => 'RENTAL', 'vendor_id' => $vendor, 'name' => 'Jalal Uddin', 'phone' => '01812334455'])
            ->assertCreated()->assertJsonPath('data.app', false)->json('data.id');
        $this->hiace = $this->as()->postJson('/api/v1/erp/transport-vehicles', ['reg_no' => 'DM-CHA-15-7788', 'name' => 'Hiace', 'category' => 'MICROBUS', 'seats' => 12, 'ownership' => 'RENTAL',
            'vendor_id' => $vendor, 'driver_id' => $this->driver, 'odometer_km' => 5000])->json('data.id');
    }

    public function test_a_driver_signs_in_with_his_pin_and_sees_todays_trips(): void
    {
        $code = DB::table('tms_drivers')->where('id', $this->driver)->value('driver_code');
        $this->assertSame('RD-0001', $code);
        $this->as()->postJson("/api/v1/transport/drivers/{$this->driver}/app-pin", ['pin' => '123456'])->assertUnprocessable()->assertJsonValidationErrors('pin');
        $this->as()->postJson("/api/v1/transport/drivers/{$this->driver}/app-pin", ['pin' => '418273'])->assertOk()->assertJsonPath('data.driver_id', 'RD-0001')->assertJsonPath('data.company_code', 'DAL');
        $this->as()->getJson("/api/v1/erp/transport-drivers/{$this->driver}")->assertJsonPath('data.app', true)->assertJsonMissingPath('data.pin_hash');
        // His own login, holding the Driver role only.
        $user = User::query()->find(DB::table('tms_drivers')->where('id', $this->driver)->value('user_id'));
        $this->assertStringEndsWith('@drivers.invalid', $user->email);
        $roles = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_roles.user_id', $user->id)->pluck('roles.name')->all();
        $this->assertSame(['DRIVER'], $roles);

        // One answer for anything wrong; then in.
        $this->postJson('/api/v1/transport/mobile/sign-in', ['company_code' => 'dal', 'driver_id' => 'rd-0001', 'pin' => '000000'])->assertForbidden()->assertJsonPath('meta.reason', 'WRONG');
        $this->postJson('/api/v1/transport/mobile/sign-in', ['company_code' => 'XXX', 'driver_id' => 'RD-0001', 'pin' => '418273'])->assertForbidden()->assertJsonPath('meta.reason', 'WRONG');
        $signed = $this->postJson('/api/v1/transport/mobile/sign-in', ['company_code' => 'dal', 'driver_id' => 'rd-0001', 'pin' => '418273'])->assertOk()
            ->assertJsonPath('data.driver.name', 'Jalal Uddin')->assertJsonPath('data.company.code', 'DAL')->assertJsonPath('data.pin_default', true)->json('data');
        $token = $signed['access_token'];

        // Today: his vehicle, the day not begun, and his trip with whom to pick up.
        $today = CarbonImmutable::now('Asia/Dhaka')->toDateString();
        $trip = $this->tripToday($today);
        $this->withToken($token)->getJson('/api/v1/transport/mobile/today')->assertOk()
            ->assertJsonPath('data.vehicle.reg_no', 'DM-CHA-15-7788')->assertJsonPath('data.duty', null)
            ->assertJsonPath('data.trips.0.trip_no', $trip)->assertJsonPath('data.trips.0.pickups.0.pickup', 'Mirpur 12')
            ->assertJsonPath('data.trips.0.pickups.0.phone', '01700000000')->assertJsonPath('data.counts.left', 1);

        // His token opens nothing but the app.
        $this->withToken($token)->getJson('/api/v1/transport/trips')->assertForbidden();
        $this->withToken($token)->getJson('/api/v1/erp/transport-vehicles')->assertForbidden();

        // His own PIN.
        $this->withToken($token)->postJson('/api/v1/transport/mobile/pin', ['current_pin' => '111222', 'pin' => '592614', 'pin_confirmation' => '592614'])->assertUnprocessable()->assertJsonValidationErrors('current_pin');
        $this->withToken($token)->postJson('/api/v1/transport/mobile/pin', ['current_pin' => '418273', 'pin' => '592614', 'pin_confirmation' => '592614'])->assertOk()->assertJsonPath('data.pin_default', false);
        $this->withToken($token)->getJson('/api/v1/transport/mobile/me')->assertOk()->assertJsonPath('data.pin_default', false);

        // Taken away: the token stops at once.
        $this->as()->deleteJson("/api/v1/transport/drivers/{$this->driver}/app-pin")->assertOk()->assertJsonPath('data.app', false);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/transport/mobile/today')->assertUnauthorized();
        $this->postJson('/api/v1/transport/mobile/sign-in', ['company_code' => 'DAL', 'driver_id' => 'RD-0001', 'pin' => '592614'])->assertForbidden();
    }

    public function test_a_company_driver_signs_in_with_his_employee_code(): void
    {
        DB::table('hr_gazettes')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->delta->id, 'name' => 'RMG 2023', 'effective_date' => '2023-12-01', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('hr_employment_types')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->delta->id, 'name' => 'Staff', 'name_bn' => 'স্টাফ', 'short_name' => 'STF', 'created_at' => now(), 'updated_at' => now()]);
        $employee = strtolower((string) Str::ulid());
        DB::table('hr_employees')->insert(['id' => $employee, 'company_id' => $this->delta->id, 'employee_code' => 'E-7001', 'card_no' => 'CE-7001', 'name' => 'Abul Kashem', 'mobile' => '01755511898',
            'status' => 'ACTIVE', 'active' => true, 'joining_date' => '2026-01-01', 'gazette_id' => DB::table('hr_gazettes')->value('id'),
            'employment_type_id' => DB::table('hr_employment_types')->value('id'), 'gross_a' => 1, 'gross_b' => 1, 'created_at' => now(), 'updated_at' => now()]);
        // He already has a login of his own (his employee code): it gains the Driver role rather than a second login.
        $own = TenantFixture::user($this->delta, 'EMPLOYEE', 'abul@delta.test');
        $own->forceFill(['employee_code' => 'E-7001'])->save();
        $driver = $this->as()->postJson('/api/v1/erp/transport-drivers', ['driver_type' => 'COMPANY', 'employee_id' => $employee, 'licence_class' => 'LIGHT'])->assertCreated()->json('data.id');
        $this->as()->postJson("/api/v1/transport/drivers/{$driver}/app-pin", ['pin' => '730159'])->assertOk();
        $this->assertSame($own->id, DB::table('tms_drivers')->where('id', $driver)->value('user_id'));
        $roles = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_roles.user_id', $own->id)->pluck('roles.name')->sort()->values()->all();
        $this->assertSame(['DRIVER', 'EMPLOYEE'], $roles);
        $this->postJson('/api/v1/transport/mobile/sign-in', ['company_code' => 'DAL', 'driver_id' => 'e-7001', 'pin' => '730159'])->assertOk()->assertJsonPath('data.driver.type', 'COMPANY');
    }

    public function test_a_driver_runs_his_day_from_the_app(): void
    {
        $this->as()->postJson("/api/v1/transport/drivers/{$this->driver}/app-pin", ['pin' => '418273'])->assertOk();
        $token = $this->postJson('/api/v1/transport/mobile/sign-in', ['company_code' => 'DAL', 'driver_id' => 'RD-0001', 'pin' => '418273'])->json('data.access_token');
        $app = fn () => $this->withToken($token);
        $photo = fn () => $app()->post('/api/v1/transport/mobile/photos', ['file' => UploadedFile::fake()->createWithContent('odo.png', base64_decode(self::PNG))], ['Accept' => 'application/json'])
            ->assertCreated()->json('data.id');
        $today = CarbonImmutable::now('Asia/Dhaka')->toDateString();
        $trip = $this->tripToday($today);

        // The rental vehicle's day, begun with the km and a photo; sent twice (the answer lost), taken once.
        $p1 = $photo();
        $duty = $app()->postJson('/api/v1/transport/mobile/duties', ['vehicle_id' => $this->hiace, 'km' => 5000, 'photo_id' => $p1, 'at' => "{$today}T07:00"])->assertCreated()->json('data.id');
        $app()->postJson('/api/v1/transport/mobile/duties', ['vehicle_id' => $this->hiace, 'km' => 5000, 'photo_id' => $p1, 'at' => "{$today}T07:00"])->assertOk()->assertJsonPath('data.id', $duty);
        $app()->getJson('/api/v1/transport/mobile/today')->assertJsonPath('data.duty.status', 'OPEN')->assertJsonPath('data.duty.id', $duty);

        // Its trip only marks the time; a road expense with its receipt, sent twice, is one.
        $app()->postJson("/api/v1/transport/mobile/trips/{$trip}/start", ['at' => "{$today}T10:00"])->assertOk()->assertJsonPath('data.status', 'STARTED');
        $app()->postJson("/api/v1/transport/mobile/trips/{$trip}/start", ['at' => "{$today}T10:00"])->assertOk();
        $receipt = $photo();
        $one = $app()->postJson("/api/v1/transport/mobile/trips/{$trip}/expenses", ['kind' => 'TOLL', 'amount' => 450, 'receipt_photo_id' => $receipt, 'client_ref' => 'exp-1'])->assertCreated()->json('data.id');
        $this->assertSame($one, $app()->postJson("/api/v1/transport/mobile/trips/{$trip}/expenses", ['kind' => 'TOLL', 'amount' => 450, 'receipt_photo_id' => $receipt, 'client_ref' => 'exp-1'])->json('data.id'));
        $app()->postJson("/api/v1/transport/mobile/trips/{$trip}/complete", ['at' => "{$today}T12:00"])->assertOk()->assertJsonPath('data.status', 'COMPLETED');
        $app()->getJson('/api/v1/transport/mobile/today')->assertJsonPath('data.trips.0.expenses.0.receipt', true)->assertJsonPath('data.counts.done', 1);

        // Fuel for his own vehicle only, once.
        $fill = ['odometer_km' => 5100, 'litres' => 20, 'unit_price' => 110, 'filled_at' => "{$today}T13:00", 'receipt_photo_id' => $photo(), 'client_ref' => 'fuel-1'];
        $fuel = $app()->postJson('/api/v1/transport/mobile/fuel', $fill)->assertCreated()->assertJsonPath('data.amount', '2200.00')->json('data.id');
        $this->assertSame($fuel, $app()->postJson('/api/v1/transport/mobile/fuel', $fill)->json('data.id'));
        $other = $this->as()->postJson('/api/v1/erp/transport-vehicles', ['reg_no' => 'DM-GA-11-0009', 'name' => 'Axio', 'category' => 'SEDAN'])->json('data.id');
        $app()->postJson('/api/v1/transport/mobile/fuel', array_merge($fill, ['vehicle_id' => $other, 'client_ref' => 'fuel-2']))->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');

        // The day ends with the km and a photo.
        $p2 = $photo();
        $app()->postJson("/api/v1/transport/mobile/duties/{$duty}/end", ['km' => 5180, 'photo_id' => $p2, 'at' => "{$today}T19:00"])->assertOk()->assertJsonPath('data.status', 'CLOSED');
        $app()->postJson("/api/v1/transport/mobile/duties/{$duty}/end", ['km' => 5180, 'photo_id' => $p2, 'at' => "{$today}T19:00"])->assertOk();

        // A breakdown: the vehicle leaves service and Transport hears at once; once even if sent twice.
        $report = ['vehicle_id' => $this->hiace, 'kind' => 'BREAKDOWN', 'problem' => 'Engine overheating', 'photo_id' => $photo(), 'client_ref' => 'bd-1'];
        $job = $app()->postJson('/api/v1/transport/mobile/breakdown', $report)->assertCreated()->json('data.job_no');
        $this->assertSame($job, $app()->postJson('/api/v1/transport/mobile/breakdown', $report)->json('data.job_no'));
        $this->assertSame('MAINTENANCE', DB::table('tms_vehicles')->where('id', $this->hiace)->value('status'));
        $this->assertTrue(DB::table('notifications')->where('user_id', $this->owner->id)->where('event_type', 'TMS_BREAKDOWN')->exists());
        $app()->postJson('/api/v1/transport/mobile/breakdown', ['vehicle_id' => $other, 'kind' => 'BREAKDOWN', 'problem' => 'x'])->assertForbidden();

        // His pay this month so far (a rental driver: OT only).
        $app()->getJson('/api/v1/transport/mobile/pay')->assertOk()->assertJsonPath('data.driver_type', 'RENTAL')->assertJsonPath('data.so_far.duties', 1);
    }

    public function test_a_driver_has_his_photos_his_trips_and_chat(): void
    {
        $this->as()->postJson("/api/v1/transport/drivers/{$this->driver}/app-pin", ['pin' => '418273'])->assertOk();
        $token = $this->postJson('/api/v1/transport/mobile/sign-in', ['company_code' => 'DAL', 'driver_id' => 'RD-0001', 'pin' => '418273'])->json('data.access_token');
        $app = fn () => $this->withToken($token);
        $photo = fn () => $app()->post('/api/v1/transport/mobile/photos', ['file' => UploadedFile::fake()->createWithContent('me.png', base64_decode(self::PNG))], ['Accept' => 'application/json'])->json('data.id');

        // His photo and his licence's, from the app; he sees only those two.
        $me = $photo();
        $licence = $photo();
        $app()->postJson('/api/v1/transport/mobile/profile', ['photo_id' => $me, 'licence_photo_id' => $licence])->assertOk()
            ->assertJsonPath('data.driver.photo_id', $me)->assertJsonPath('data.driver.licence_photo_id', $licence)->assertJsonPath('data.driver.vehicle', 'DM-CHA-15-7788');
        $app()->get("/api/v1/transport/mobile/files/{$me}")->assertOk();
        $app()->get('/api/v1/transport/mobile/files/'.$photo())->assertNotFound();
        // Transport sees them on the web.
        $this->as()->getJson("/api/v1/erp/transport-drivers/{$this->driver}")->assertJsonPath('data.photo_url', "/api/files/{$me}/download");

        // His trips beyond today.
        $today = CarbonImmutable::now('Asia/Dhaka')->toDateString();
        $trip = $this->tripToday($today);
        $app()->getJson('/api/v1/transport/mobile/trips')->assertOk()->assertJsonPath('data.trips.0.trip_no', $trip)->assertJsonPath('data.today', $today);
        $app()->getJson('/api/v1/transport/mobile/today')->assertOk()->assertJsonPath('data.month.trips', 0);

        // Chat, as every user: he finds the owner, and the owner finds him — with his photo, no hidden address.
        $app()->getJson('/api/v1/chat/contacts')->assertOk();
        $driverUser = DB::table('tms_drivers')->where('id', $this->driver)->value('user_id');
        $card = collect($this->as()->getJson('/api/v1/chat/contacts')->json('data'))->firstWhere('id', $driverUser);
        $this->assertNotNull($card);
        $this->assertTrue($card['photo']);
        $this->assertNull($card['email']);
        $this->as()->get("/api/v1/chat/avatars/{$driverUser}")->assertOk();
    }

    /**
     * An employee asks from the app, Transport gives the vehicle, the driver
     * accepts, starts and ends it — and the employee sees each step and hears
     * of the acceptance and the start (user, 2026-12-03).
     */
    public function test_an_employee_asks_and_the_driver_accepts_starts_and_ends(): void
    {
        $employee = TenantFixture::user($this->delta, 'EMPLOYEE', 'karim@delta.test');
        $mine = fn () => $this->withToken(app(IssueApiToken::class)->forUser($employee, $this->delta->id, 'Phone')['plain']);
        $mine()->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.company.transport', true);
        $tomorrow = now('Asia/Dhaka')->addDay()->toDateString();
        $no = $mine()->postJson('/api/v1/transport/requests', ['from_place' => 'Mirpur 10 circle', 'to_place' => 'NCL', 'trip_kind' => 'ONE_WAY',
            'depart_date' => $tomorrow, 'depart_time' => '08:30', 'extra_passengers' => 1, 'with_me' => true, 'purpose' => 'Buyer visit'])->assertCreated()->assertJsonPath('data.status', 'PENDING')
            // "Me" counts the requester though he is not in HR.
            ->assertJsonPath('data.passengers', 2)->assertJsonPath('data.passenger_names', [$employee->name])->json('data.request_no');

        $this->as()->postJson("/api/v1/transport/drivers/{$this->driver}/app-pin", ['pin' => '418273'])->assertOk();
        $trip = $this->as()->postJson('/api/v1/transport/trips', ['request_nos' => [$no], 'vehicle_id' => $this->hiace, 'confirm' => true])->assertCreated()->json('data.trip_no');
        $mine()->getJson("/api/v1/transport/requests/{$no}")->assertJsonPath('data.status', 'ASSIGNED')->assertJsonPath('data.driver', 'Jalal Uddin')->assertJsonPath('data.accepted_at', null);
        $this->as()->getJson("/api/v1/transport/trips/{$trip}")->assertJsonPath('data.accepted_at', null);

        $token = $this->postJson('/api/v1/transport/mobile/sign-in', ['company_code' => 'DAL', 'driver_id' => 'RD-0001', 'pin' => '418273'])->json('data.access_token');
        $app = fn () => $this->withToken($token);
        $app()->postJson("/api/v1/transport/mobile/trips/{$trip}/accept", ['client_ref' => 'a1'])->assertOk()->assertJsonPath('data.status', 'SCHEDULED');
        $accepted = $mine()->getJson("/api/v1/transport/requests/{$no}")->json('data.accepted_at');
        $this->assertNotNull($accepted);
        $app()->postJson("/api/v1/transport/mobile/trips/{$trip}/accept", ['client_ref' => 'a1'])->assertOk();
        $this->assertSame(1, DB::table('notifications')->where('user_id', $employee->id)->where('event_type', 'TMS_TRIP_ACCEPTED')->count());
        $app()->getJson('/api/v1/transport/mobile/trips')->assertJsonPath('data.trips.0.accepted_at', $accepted);

        $app()->postJson("/api/v1/transport/mobile/trips/{$trip}/start", ['at' => "{$tomorrow}T08:35"])->assertOk()->assertJsonPath('data.status', 'STARTED');
        $mine()->getJson("/api/v1/transport/requests/{$no}")->assertJsonPath('data.status', 'IN_PROGRESS')->assertJsonPath('data.started_at', "{$tomorrow}T08:35");
        $this->assertSame(1, DB::table('notifications')->where('user_id', $employee->id)->where('event_type', 'TMS_TRIP_STARTED')->count());
        $app()->postJson("/api/v1/transport/mobile/trips/{$trip}/accept")->assertOk();
        $app()->postJson("/api/v1/transport/mobile/trips/{$trip}/complete", ['at' => "{$tomorrow}T09:40"])->assertOk();
        $mine()->getJson('/api/v1/transport/requests?scope=mine')->assertJsonPath('data.0.status', 'COMPLETED')->assertJsonPath('data.0.ended_at', "{$tomorrow}T09:40");

        // Where the platform has Transport off, nobody asks.
        DB::table('company_modules')->where('company_id', $this->delta->id)->update(['enabled' => false]);
        LicensedModules::forget();
        $mine()->getJson('/api/v1/auth/me')->assertJsonPath('data.company.transport', false);
        $mine()->postJson('/api/v1/transport/requests', ['from_place' => 'Mirpur', 'to_place' => 'NCL', 'trip_kind' => 'ONE_WAY', 'depart_date' => $tomorrow, 'depart_time' => '08:30', 'purpose' => 'x'])->assertForbidden();
    }

    private function tripToday(string $today): string
    {
        $tripId = (string) Str::ulid();
        $no = 'TP-'.now('Asia/Dhaka')->format('ym').'-0001';
        $start = CarbonImmutable::parse("{$today} 10:00", 'Asia/Dhaka')->utc();
        DB::table('tms_trips')->insert(['id' => $tripId, 'company_id' => $this->delta->id, 'trip_no' => $no, 'vehicle_id' => $this->hiace, 'driver_id' => $this->driver, 'destination' => 'NCL',
            'planned_start_at' => $start, 'planned_end_at' => $start, 'passengers' => 2, 'status' => 'SCHEDULED', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('tms_requests')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->delta->id, 'request_no' => 'TR-'.now('Asia/Dhaka')->format('ym').'-0001', 'requested_by' => $this->owner->id,
            'from_place' => 'Mirpur 12', 'to_place' => 'NCL', 'trip_kind' => 'ONE_WAY', 'depart_at' => $start, 'passengers' => 2, 'purpose' => 'Meeting', 'status' => 'ASSIGNED',
            'trip_id' => $tripId, 'contact_phone' => '01700000000', 'created_at' => now(), 'updated_at' => now()]);

        return $no;
    }

    private function as(): static
    {
        return $this->withToken(app(IssueApiToken::class)->forUser($this->owner, $this->delta->id, 'Test token')['plain']);
    }
}
