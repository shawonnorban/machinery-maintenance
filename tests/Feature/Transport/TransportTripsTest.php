<?php

declare(strict_types=1);

namespace Tests\Feature\Transport;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Support\LicensedModules;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Transport\Models\TmsSetting;
use App\Modules\Transport\Support\TripPay;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\TenantFixture;
use Tests\TestCase;

/**
 * Transport step 2 (AnnotechERP 39), as Norban works (user, 2026-12-02):
 * anyone asks for a vehicle — a written pickup point, a destination (the
 * factories, or written), the day and starting time, a phone for the driver
 * — and the Transport admin gives a vehicle; its own driver goes with it
 * (another only when absent), several requests of the same day share one,
 * nothing has a "back by". An office vehicle runs trip by trip with the
 * odometer and its photo; a rental vehicle by the day (daily duty). Night
 * bill only for company drivers, OT only for rental drivers, holiday pay
 * only for ticked drivers — by the hour or fixed, as set.
 */
class TransportTripsTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private Company $delta;

    private User $owner;

    private string $sedan;

    private string $bus;

    private string $hiace;

    private string $companyDriver;

    private string $rentalDriver;

    private string $port;

    private string $airport;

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

        $employee = $this->employee('1708', 'Ismail Sarkar');
        $this->companyDriver = $this->as()->postJson('/api/v1/erp/transport-drivers', ['driver_type' => 'COMPANY', 'employee_id' => $employee, 'licence_class' => 'LIGHT', 'licence_expiry' => '2030-01-01', 'holiday_pay' => true])->json('data.id');
        $vendor = $this->as()->postJson('/api/v1/erp/transport-vendors', ['name' => 'Rahman Rent-A-Car'])->json('data.id');
        $this->rentalDriver = $this->as()->postJson('/api/v1/erp/transport-drivers', ['driver_type' => 'RENTAL', 'vendor_id' => $vendor, 'name' => 'Jalal Uddin', 'licence_class' => 'HEAVY', 'licence_expiry' => '2030-01-01'])->json('data.id');
        $this->sedan = $this->as()->postJson('/api/v1/erp/transport-vehicles', ['reg_no' => 'DM-GA-11-0001', 'name' => 'Toyota Axio', 'category' => 'SEDAN', 'seats' => 4, 'odometer_km' => 1000, 'driver_id' => $this->companyDriver])
            ->assertJsonPath('data.driver', 'Ismail Sarkar')->json('data.id');
        $this->bus = $this->as()->postJson('/api/v1/erp/transport-vehicles', ['reg_no' => 'DM-BA-11-0002', 'name' => 'Office Bus', 'category' => 'BUS', 'seats' => 40, 'driver_id' => $this->companyDriver])->json('data.id');
        $this->hiace = $this->as()->postJson('/api/v1/erp/transport-vehicles', ['reg_no' => 'DM-CHA-15-7788', 'name' => 'Hiace (Rental)', 'category' => 'MICROBUS', 'seats' => 12, 'ownership' => 'RENTAL', 'vendor_id' => $vendor, 'driver_id' => $this->rentalDriver, 'odometer_km' => 5000])->json('data.id');
        $this->port = $this->as()->postJson('/api/v1/erp/transport-destinations', ['name' => 'Chittagong Port'])->json('data.id');
        $this->airport = $this->as()->postJson('/api/v1/erp/transport-destinations', ['name' => 'Airport'])->json('data.id');
        $base = ['effective_from' => '2026-01-01', 'duty_start' => '08:00', 'night_bill_after' => '22:00', 'night_bill_amount' => 300, 'holiday_duty_amount' => 500, 'ot_rate' => 60];
        // A company driver's OT: a fixed 300 a day once past the duty end (user, 2026-12-02).
        $this->as()->postJson('/api/v1/erp/transport-settings', ['driver_type' => 'COMPANY', 'duty_end' => '17:00', 'ot_mode' => 'FIXED', 'ot_amount' => 300] + $base)->assertCreated();
        $this->as()->postJson('/api/v1/erp/transport-settings', ['driver_type' => 'RENTAL', 'duty_end' => '18:00', 'duty_limit_hours' => 10] + $base)->assertCreated();
    }

    public function test_anyone_asks_for_a_vehicle_and_the_admin_may_refuse(): void
    {
        $day = $this->day(CarbonInterface::WEDNESDAY);
        // The pickup point is written and needed; the destination is picked or written.
        $this->as()->postJson('/api/v1/transport/requests', ['to_place' => 'NCL', 'trip_kind' => 'ONE_WAY', 'depart_date' => $day, 'depart_time' => '09:00', 'purpose' => 'Meeting'])
            ->assertUnprocessable()->assertJsonValidationErrors('from_place');
        $this->as()->postJson('/api/v1/transport/requests', ['from_place' => 'Mirpur 12', 'trip_kind' => 'ONE_WAY', 'depart_date' => $day, 'depart_time' => '09:00', 'purpose' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors('to_destination_id');
        $this->as()->postJson('/api/v1/transport/requests', ['from_place' => 'Mirpur 12', 'to_place' => 'Gulshan', 'trip_kind' => 'ONE_WAY', 'purpose' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors(['depart_date', 'depart_time']);
        $this->as()->postJson('/api/v1/transport/requests', ['from_place' => 'Mirpur 12', 'to_place' => 'Gulshan', 'trip_kind' => 'ONE_WAY', 'depart_date' => '2020-01-01', 'depart_time' => '09:00', 'purpose' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors('depart_at');

        // The day and the starting time; the round trip has no return time.
        $no = $this->as()->postJson('/api/v1/transport/requests', ['from_place' => 'Mirpur 12', 'to_destination_id' => $this->port, 'contact_phone' => '01711000000', 'trip_kind' => 'ROUND',
            'depart_date' => $day, 'depart_time' => '07:45', 'extra_passengers' => 2, 'purpose' => 'Shipment documents'])->assertCreated()
            ->assertJsonPath('data.route', 'Mirpur 12 → Chittagong Port')->assertJsonPath('data.depart_at', "{$day}T07:45")->assertJsonPath('data.return_at', null)
            ->assertJsonPath('data.contact_phone', '01711000000')->json('data.request_no');
        $this->assertMatchesRegularExpression('/^TR-\d{4}-0001$/', $no);

        // Everyone of the company may ask — a viewer with no transport permission too — and the admins hear of it.
        $admin = TenantFixture::user($this->delta, 'FACTORY_ADMIN', 'admin@delta.test');
        $viewer = TenantFixture::user($this->delta, 'VIEWER', 'viewer@delta.test');
        $this->withToken($this->token($viewer))->getJson('/api/v1/transport/options')->assertOk()->assertJsonPath('data.destinations.0.name', 'NCL — Norban Comtex Ltd');
        $this->withToken($this->token($viewer))->postJson('/api/v1/transport/requests', ['from_place' => 'Azimpur', 'to_place' => 'Bank', 'trip_kind' => 'ONE_WAY', 'depart_date' => $day, 'depart_time' => '11:00', 'purpose' => 'Bank work'])->assertCreated();
        $this->assertSame(1, DB::table('notifications')->where('event_type', 'TMS_REQUEST_NEW')->where('user_id', $admin->id)->count());
        $this->withToken($this->token($viewer))->getJson('/api/v1/transport/requests')->assertOk()->assertJsonCount(1, 'data');
        $this->withToken($this->token($viewer))->getJson('/api/v1/transport/requests?scope=all')->assertForbidden();
        $this->withToken($this->token($viewer))->getJson("/api/v1/transport/requests/{$no}")->assertNotFound();
        $this->withToken($this->token($viewer))->postJson('/api/v1/transport/trips', ['request_nos' => [$no], 'vehicle_id' => $this->sedan])->assertForbidden();

        $this->as()->postJson("/api/v1/transport/requests/{$no}/reject", [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->as()->postJson("/api/v1/transport/requests/{$no}/reject", ['reason' => 'No vehicle that day'])->assertOk()->assertJsonPath('data.status', 'REJECTED');
        $this->as()->postJson("/api/v1/transport/requests/{$no}/cancel")->assertUnprocessable();

        // Once someone's own role runs Transport (HR here), a new request is theirs to hear of — not every admin's (user, 2026-12-23).
        $hr = TenantFixture::user($this->delta, 'HR_HEAD', 'hr@delta.test');
        $this->withToken($this->token($viewer))->postJson('/api/v1/transport/requests', ['from_place' => 'Azimpur', 'to_place' => 'Bank', 'trip_kind' => 'ONE_WAY', 'depart_date' => $day, 'depart_time' => '15:00', 'purpose' => 'Bank work again'])->assertCreated();
        $this->assertSame(1, DB::table('notifications')->where('event_type', 'TMS_REQUEST_NEW')->where('user_id', $hr->id)->count());
        $this->assertSame(1, DB::table('notifications')->where('event_type', 'TMS_REQUEST_NEW')->where('user_id', $admin->id)->count()); // still only the first one
    }

    public function test_a_vehicle_goes_with_its_own_driver_and_carries_the_days_requests(): void
    {
        $day = $this->day(CarbonInterface::WEDNESDAY);
        $a = $this->request($day, '07:30', $this->port, 2)->json('data.request_no');
        $b = $this->request($day, '07:45', $this->airport, 3)->json('data.request_no');

        // Another day does not share a trip; five people do not fit four seats.
        $later = $this->request(CarbonImmutable::parse($day)->addDay()->toDateString(), '09:00', $this->port, 1)->json('data.request_no');
        $this->as()->postJson('/api/v1/transport/trips', ['request_nos' => [$a, $later], 'vehicle_id' => $this->bus])->assertUnprocessable()->assertJsonValidationErrors('request_nos');
        $this->as()->postJson('/api/v1/transport/trips', ['request_nos' => [$a, $b], 'vehicle_id' => $this->sedan])->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');

        // A light licence on a bus only warns; confirmed, the trip keeps it. The bus's own driver goes; different places share it.
        $this->as()->postJson('/api/v1/transport/trips', ['request_nos' => [$a, $b], 'vehicle_id' => $this->bus])->assertOk()->assertJsonPath('data.needs_confirm', true)->assertJsonCount(1, 'data.warnings');
        $trip = $this->as()->postJson('/api/v1/transport/trips', ['request_nos' => [$a, $b], 'vehicle_id' => $this->bus, 'confirm' => true])->assertCreated()
            ->assertJsonPath('data.driver', 'Ismail Sarkar')->assertJsonPath('data.passengers', 5)->assertJsonPath('data.destination', 'Chittagong Port / Airport')
            ->assertJsonPath('data.planned_start_at', "{$day}T07:30")->assertJsonPath('data.planned_end_at', null)->assertJsonCount(1, 'data.warnings')->json('data.trip_no');
        $this->assertMatchesRegularExpression('/^TP-\d{4}-0001$/', $trip);
        $this->as()->getJson("/api/v1/transport/trips/{$trip}")->assertJsonPath('data.requests.0.pickup', 'Mirpur 12')->assertJsonPath('data.requests.1.to', 'Airport')
            ->assertJsonPath('data.requests.0.contact_phone', '01711000000');

        // No driver of its own, no alternative: no trip. The vehicle may serve more requests the same day (no time clash).
        $c = $this->request($day, '10:00', $this->port, 1)->json('data.request_no');
        $driverless = $this->as()->postJson('/api/v1/erp/transport-vehicles', ['reg_no' => 'DM-GA-11-0009', 'name' => 'Spare Car', 'category' => 'SEDAN', 'seats' => 4])->json('data.id');
        $this->as()->postJson('/api/v1/transport/trips', ['request_nos' => [$c], 'vehicle_id' => $driverless])->assertUnprocessable()->assertJsonValidationErrors('driver_id');
        $this->as()->postJson('/api/v1/transport/trips', ['request_nos' => [$c], 'vehicle_id' => $this->bus, 'confirm' => true])->assertCreated();
        // The vehicle's driver is absent: an alternative one.
        $d = $this->request($day, '11:00', $this->port, 1)->json('data.request_no');
        $this->as()->postJson('/api/v1/transport/trips', ['request_nos' => [$d], 'vehicle_id' => $this->sedan, 'driver_id' => $this->rentalDriver])->assertCreated()->assertJsonPath('data.driver', 'Jalal Uddin');

        // A clerk's request, given a vehicle by the admin: the clerk hears the driver and his phone; nobody hears of his own act.
        $clerk = TenantFixture::user($this->delta, 'STOREKEEPER', 'clerk@delta.test');
        $mine = $this->withToken($this->token($clerk))->postJson('/api/v1/transport/requests', ['from_place' => 'Azimpur', 'to_place' => 'Bank', 'trip_kind' => 'ONE_WAY', 'depart_date' => $day, 'depart_time' => '15:00', 'purpose' => 'Bank work'])->json('data.request_no');
        $this->as()->postJson('/api/v1/transport/trips', ['request_nos' => [$mine], 'vehicle_id' => $this->hiace])->assertCreated();
        $this->assertSame(1, DB::table('notifications')->where('event_type', 'TMS_REQUEST_ASSIGNED')->where('user_id', $clerk->id)->count());
        $this->assertSame(0, DB::table('notifications')->where('event_type', 'TMS_REQUEST_ASSIGNED')->where('user_id', $this->owner->id)->count());

        // Cancelling a trip sends its requests back to waiting.
        $this->as()->postJson("/api/v1/transport/trips/{$trip}/cancel", ['reason' => 'Bus broke down'])->assertOk()->assertJsonPath('data.status', 'CANCELLED');
        $this->as()->getJson("/api/v1/transport/requests/{$a}")->assertJsonPath('data.status', 'PENDING')->assertJsonPath('data.trip_no', null);
    }

    public function test_an_office_vehicle_runs_trip_by_trip_with_the_odometer_photo(): void
    {
        $wednesday = $this->day(CarbonInterface::WEDNESDAY);
        $trip = $this->trip($wednesday, '08:00', $this->sedan);
        $this->as()->postJson("/api/v1/transport/trips/{$trip}/start", ['km' => 1000, 'at' => "{$wednesday}T08:00"])->assertUnprocessable()->assertJsonValidationErrors('photo_id');
        $this->as()->postJson("/api/v1/transport/trips/{$trip}/start", ['km' => 900, 'photo_id' => $this->photo(), 'at' => "{$wednesday}T08:00"])->assertUnprocessable()->assertJsonValidationErrors('km');
        $this->as()->postJson("/api/v1/transport/trips/{$trip}/start", ['km' => 1000, 'photo_id' => 'nope', 'at' => "{$wednesday}T08:00"])->assertUnprocessable()->assertJsonValidationErrors('photo_id');
        $this->as()->postJson("/api/v1/transport/trips/{$trip}/start", ['km' => 1000, 'photo_id' => $this->photo(), 'at' => "{$wednesday}T08:00"])->assertOk()->assertJsonPath('data.status', 'STARTED');
        $this->as()->postJson("/api/v1/transport/trips/{$trip}/expenses", ['kind' => 'TOLL', 'amount' => 450, 'note' => 'Meghna bridge'])->assertCreated();
        // A company driver back at 23:30 on a working day: OT from the duty end (17:00), the fixed 300; no night bill any more.
        $this->as()->postJson("/api/v1/transport/trips/{$trip}/complete", ['km' => 1265, 'photo_id' => $this->photo(), 'at' => "{$wednesday}T23:30"])->assertOk()
            ->assertJsonPath('data.distance_km', 265)->assertJsonPath('data.night_bill', '0.00')->assertJsonPath('data.ot_minutes', 390)->assertJsonPath('data.ot_amount', '300.00')->assertJsonPath('data.pay_total', '300.00');
        $this->assertSame(1265, (int) DB::table('tms_vehicles')->where('id', $this->sedan)->value('odometer_km'));
        $this->assertNotNull($this->as()->getJson("/api/v1/transport/trips/{$trip}")->json('data.start_photo'));
        // A second late trip the same night: the fixed OT is paid once a day.
        $second = $this->trip($wednesday, '22:30', $this->sedan);
        $this->as()->postJson("/api/v1/transport/trips/{$second}/start", ['km' => 1265, 'photo_id' => $this->photo(), 'at' => "{$wednesday}T22:30"])->assertOk();
        $this->as()->postJson("/api/v1/transport/trips/{$second}/complete", ['km' => 1280, 'photo_id' => $this->photo(), 'at' => "{$wednesday}T23:50"])->assertOk()->assertJsonPath('data.ot_amount', '0.00');

        // Friday (the weekly off), a driver ticked for holiday pay: the fixed holiday amount, no OT.
        $friday = $this->day(CarbonInterface::FRIDAY);
        $trip = $this->trip($friday, '09:00', $this->sedan);
        $this->as()->postJson("/api/v1/transport/trips/{$trip}/start", ['km' => 1280, 'photo_id' => $this->photo(), 'at' => "{$friday}T09:00"])->assertOk();
        $this->as()->postJson("/api/v1/transport/trips/{$trip}/complete", ['km' => 1300, 'photo_id' => $this->photo(), 'at' => "{$friday}T14:00"])->assertOk()
            ->assertJsonPath('data.holiday', true)->assertJsonPath('data.holiday_bill', '500.00')->assertJsonPath('data.ot_minutes', 0)->assertJsonPath('data.pay_total', '500.00');

        // Correction (2026-12-03): the Wednesday trip really ended at 16:30 — no OT; km corrected; logged with the reason.
        $wed = DB::table('tms_trips')->whereDate('started_at', '>=', $wednesday)->orderBy('started_at')->value('trip_no');
        $this->as()->patchJson("/api/v1/transport/trips/{$wed}/correct", ['started_at' => "{$wednesday}T08:00", 'ended_at' => "{$wednesday}T16:30", 'start_km' => 1000, 'end_km' => 1250])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->as()->patchJson("/api/v1/transport/trips/{$wed}/correct", ['reason' => 'Driver wrote the wrong time', 'started_at' => "{$wednesday}T08:00", 'ended_at' => "{$wednesday}T07:00", 'start_km' => 1000, 'end_km' => 1250])
            ->assertUnprocessable()->assertJsonValidationErrors('ended_at');
        $this->as()->patchJson("/api/v1/transport/trips/{$wed}/correct", ['reason' => 'Driver wrote the wrong time', 'started_at' => "{$wednesday}T08:00", 'ended_at' => "{$wednesday}T16:30", 'start_km' => 1000, 'end_km' => 1250])
            ->assertOk()->assertJsonPath('data.pay_total', '0.00');
        $this->as()->getJson("/api/v1/transport/trips/{$wed}")->assertJsonPath('data.distance_km', 250)->assertJsonPath('data.ot_minutes', 0);
        $this->as()->getJson('/api/v1/transport/corrections/TRIP/'.DB::table('tms_trips')->where('trip_no', $wed)->value('id'))->assertJsonPath('data.0.changes.end_km', ['1265', '1250']);
    }

    public function test_a_rental_vehicle_runs_by_the_day(): void
    {
        $day = $this->day(CarbonInterface::WEDNESDAY);
        $trip = $this->trip($day, '07:30', $this->hiace);
        $this->as()->postJson('/api/v1/transport/duties', ['vehicle_id' => $this->sedan, 'km' => 1000, 'photo_id' => $this->photo(), 'at' => "{$day}T07:00"])
            ->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
        $this->as()->postJson('/api/v1/transport/duties', ['vehicle_id' => $this->hiace, 'km' => 5000, 'at' => "{$day}T07:00"])->assertUnprocessable()->assertJsonValidationErrors('photo_id');
        $this->as()->postJson('/api/v1/transport/duties', ['vehicle_id' => $this->hiace, 'km' => 4990, 'photo_id' => $this->photo(), 'at' => "{$day}T07:00"])->assertUnprocessable()->assertJsonValidationErrors('km');
        $duty = $this->as()->postJson('/api/v1/transport/duties', ['vehicle_id' => $this->hiace, 'km' => 5000, 'photo_id' => $this->photo(), 'at' => "{$day}T07:00"])->assertCreated()
            ->assertJsonPath('data.driver', 'Jalal Uddin')->json('data');
        $this->assertStringStartsWith($trip, $duty['trips'][0]);
        $this->as()->postJson('/api/v1/transport/duties', ['vehicle_id' => $this->hiace, 'km' => 5000, 'photo_id' => $this->photo(), 'at' => "{$day}T09:00"])->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');

        // Its trips mark only the time — no km, no photo, no pay of their own.
        $this->as()->postJson("/api/v1/transport/trips/{$trip}/start", ['at' => "{$day}T07:30"])->assertOk()->assertJsonPath('data.by_day', true)->assertJsonPath('data.start_km', null);
        $this->as()->postJson("/api/v1/transport/trips/{$trip}/complete", ['at' => "{$day}T09:30"])->assertOk()->assertJsonPath('data.status', 'COMPLETED')->assertJsonPath('data.pay_total', '0.00');

        // The day 07:00–19:00 with duty 08:00–18:00: OT only after the duty end — one hour at 60; the hour before 08:00 is not OT.
        $this->as()->postJson("/api/v1/transport/duties/{$duty['id']}/end", ['km' => 4999, 'photo_id' => $this->photo(), 'at' => "{$day}T19:00"])->assertUnprocessable()->assertJsonValidationErrors('km');
        $this->as()->postJson("/api/v1/transport/duties/{$duty['id']}/end", ['km' => 5180, 'photo_id' => $this->photo(), 'at' => "{$day}T19:00"])->assertOk()
            ->assertJsonPath('data.status', 'CLOSED')->assertJsonPath('data.distance_km', 180)->assertJsonPath('data.ot_amount', '60.00')
            ->assertJsonPath('data.holiday_bill', '0.00')->assertJsonPath('data.pay_total', '60.00');
        $this->assertSame(5180, (int) DB::table('tms_vehicles')->where('id', $this->hiace)->value('odometer_km'));
        $this->as()->getJson("/api/v1/transport/duties?date={$day}")->assertJsonCount(1, 'data.rows')->assertJsonPath('data.vehicles.0.started', true);

        $schedule = $this->as()->getJson("/api/v1/transport/schedule?date={$day}")->assertOk()->json('data');
        $hiace = collect($schedule['vehicles'])->firstWhere('reg_no', 'DM-CHA-15-7788');
        $this->assertSame(420, $hiace['duty']['from_min']);
        $this->assertSame(1140, $hiace['duty']['to_min']);
        $this->assertSame(450, $hiace['trips'][0]['from_min']);
        // The board: its trip done, the vehicle is free again, with its own driver beside it.
        $this->assertSame('FREE', $hiace['state']);
        $this->assertSame(1, $hiace['done']);
        $this->assertSame('Jalal Uddin', $hiace['driver']);
        $this->assertSame(collect($schedule['vehicles'])->where('state', 'FREE')->count(), $schedule['summary']['free']);
    }

    public function test_ot_and_holiday_pay_by_the_way_set(): void
    {
        $s = new TmsSetting(['duty_start' => '08:00:00', 'duty_end' => '17:00:00', 'ot_mode' => 'KM', 'ot_amount' => 300, 'ot_rate' => 10,
            'holiday_mode' => 'KM', 'holiday_duty_amount' => 500, 'holiday_rate' => 5]);
        $at = fn (string $t) => CarbonImmutable::parse($t, 'Asia/Dhaka');
        // By the km: 310 km over 08:00–23:30, 390 of its 930 minutes past 17:00 → 130 km at 10. Never a night bill.
        $out = TripPay::amounts($s, 'COMPANY', false, false, $at('2026-12-09 08:00'), $at('2026-12-09 23:30'), km: 310);
        $this->assertSame(1300.0, $out['ot_amount']);
        $this->assertSame(0.0, $out['night_bill']);
        // A holiday by the km for a driver ticked for it; not ticked, nothing.
        $this->assertSame(500.0, TripPay::amounts($s, 'COMPANY', true, true, $at('2026-12-11 09:00'), $at('2026-12-11 13:00'), km: 100)['holiday_bill']);
        $this->assertSame(0.0, TripPay::amounts($s, 'COMPANY', false, true, $at('2026-12-11 09:00'), $at('2026-12-11 13:00'), km: 100)['holiday_bill']);
        // The driver's own way: by the hour at 60 — two hours after 17:00; starting early is no OT.
        $hourly = (object) ['ot_mode' => 'HOURLY', 'ot_rate' => 60, 'holiday_mode' => null, 'holiday_rate' => null];
        $this->assertSame(120.0, TripPay::amounts($s, 'RENTAL', false, false, $at('2026-12-09 08:00'), $at('2026-12-09 19:00'), driver: $hourly)['ot_amount']);
        $this->assertSame(0.0, TripPay::amounts($s, 'RENTAL', false, false, $at('2026-12-09 06:00'), $at('2026-12-09 17:00'), driver: $hourly)['ot_amount']);
        // A driver with no OT at all.
        $none = (object) ['ot_mode' => 'NONE', 'ot_rate' => null, 'holiday_mode' => null, 'holiday_rate' => null];
        $this->assertSame(0.0, TripPay::amounts($s, 'RENTAL', false, false, $at('2026-12-09 08:00'), $at('2026-12-09 19:00'), driver: $none)['ot_amount']);
        // A night duty 20:00–05:00 ends the next morning: back at 07:00 is two hours over.
        $night = new TmsSetting(['duty_start' => '20:00:00', 'duty_end' => '05:00:00', 'ot_mode' => 'HOURLY', 'ot_rate' => 60, 'holiday_mode' => 'FIXED']);
        $this->assertSame(120.0, TripPay::amounts($night, 'RENTAL', false, false, $at('2026-12-09 20:00'), $at('2026-12-10 07:00'))['ot_amount']);
    }

    /** The next such weekday, at least two days ahead (Dhaka). */
    private function day(int $weekday): string
    {
        return CarbonImmutable::now('Asia/Dhaka')->addDays(2)->next($weekday)->toDateString();
    }

    private function request(string $day, string $time, string $to, int $people): TestResponse
    {
        return $this->as()->postJson('/api/v1/transport/requests', ['from_place' => 'Mirpur 12', 'to_destination_id' => $to, 'contact_phone' => '01711000000', 'trip_kind' => 'ONE_WAY',
            'depart_date' => $day, 'depart_time' => $time, 'extra_passengers' => $people, 'purpose' => 'Shipment documents'])->assertCreated();
    }

    private function trip(string $day, string $start, string $vehicle): string
    {
        $no = $this->request($day, $start, $this->port, 1)->json('data.request_no');

        return $this->as()->postJson('/api/v1/transport/trips', ['request_nos' => [$no], 'vehicle_id' => $vehicle, 'confirm' => true])->assertCreated()->json('data.trip_no');
    }

    private function photo(): string
    {
        return $this->as()->post('/api/v1/transport/photos', ['file' => UploadedFile::fake()->createWithContent('odometer.png', base64_decode(self::PNG))], ['Accept' => 'application/json'])
            ->assertCreated()->json('data.id');
    }

    private function employee(string $code, string $name): string
    {
        if (! DB::table('hr_gazettes')->exists()) {
            DB::table('hr_gazettes')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->delta->id, 'name' => 'RMG 2023', 'effective_date' => '2023-12-01', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('hr_employment_types')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->delta->id, 'name' => 'Staff', 'name_bn' => 'স্টাফ', 'short_name' => 'STF', 'created_at' => now(), 'updated_at' => now()]);
        }
        $id = strtolower((string) Str::ulid());
        DB::table('hr_employees')->insert(['id' => $id, 'company_id' => $this->delta->id, 'employee_code' => $code, 'card_no' => 'C'.$code, 'name' => $name, 'mobile' => '01755511898',
            'status' => 'ACTIVE', 'active' => true, 'joining_date' => '2026-01-01', 'gazette_id' => DB::table('hr_gazettes')->value('id'),
            'employment_type_id' => DB::table('hr_employment_types')->value('id'), 'gross_a' => 1, 'gross_b' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function token(User $user): string
    {
        return app(IssueApiToken::class)->forUser($user, $this->delta->id, 'Test token')['plain'];
    }

    private function as(): static
    {
        return $this->withToken($this->token($this->owner));
    }
}
