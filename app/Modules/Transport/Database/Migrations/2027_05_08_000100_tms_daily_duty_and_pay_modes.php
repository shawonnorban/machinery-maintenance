<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Transport step 2, as Norban works (user, 2026-12-02):
 *  - there is no staff bus — staff ride the rental and office vehicles;
 *  - a rental vehicle's driver starts the day with the odometer (and a photo)
 *    and ends it the same way; requests in between carry no km — the daily
 *    duty (tms_duties). An office vehicle starts and ends each trip with the
 *    odometer and a photo;
 *  - every vehicle has its own driver (an alternative one only when absent),
 *    and a trip has no "back by" — nobody can say when he returns;
 *  - night bill (company drivers only) and holiday pay are paid by the hour
 *    or as a fixed amount, chosen once per driver type in the settings; the
 *    holiday pay goes to some drivers, not all.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tms_vehicles', function (Blueprint $table): void {
            $table->foreignUlid('driver_id')->nullable()->after('vendor_id')->constrained('tms_drivers')->nullOnDelete();
        });
        Schema::table('tms_drivers', function (Blueprint $table): void {
            $table->boolean('holiday_pay')->default(false)->after('licence_expiry');
        });
        Schema::table('tms_settings', function (Blueprint $table): void {
            $table->string('night_mode', 8)->default('FIXED')->after('night_bill_after'); // FIXED | HOURLY (company drivers)
            $table->decimal('night_rate', 10, 2)->default(0)->after('night_bill_amount'); // per hour after the night limit
            $table->string('holiday_mode', 8)->default('FIXED')->after('night_rate'); // FIXED | HOURLY
            $table->decimal('holiday_rate', 10, 2)->default(0)->after('holiday_duty_amount'); // per hour on a holiday
        });

        Schema::create('tms_duties', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('vehicle_id')->constrained('tms_vehicles')->restrictOnDelete();
            $table->foreignUlid('driver_id')->constrained('tms_drivers')->restrictOnDelete();
            $table->date('duty_date'); // the Dhaka day it started
            $table->string('status', 8)->default('OPEN'); // OPEN | CLOSED
            $table->unsignedInteger('start_km');
            $table->ulid('start_photo_id')->nullable();
            $table->timestamp('started_at');
            $table->unsignedInteger('end_km')->nullable();
            $table->ulid('end_photo_id')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->foreignUlid('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('ended_by')->nullable()->constrained('users')->nullOnDelete();
            // The driver's pay for the day (DutyPay), worked out when it ends.
            $table->foreignUlid('setting_id')->nullable()->constrained('tms_settings')->nullOnDelete();
            $table->boolean('holiday')->default(false);
            $table->unsignedInteger('duty_minutes')->default(0);
            $table->unsignedInteger('ot_minutes')->default(0);
            $table->decimal('ot_amount', 10, 2)->default(0);
            $table->decimal('holiday_bill', 10, 2)->default(0);
            $table->decimal('pay_total', 10, 2)->default(0);
            $table->text('remarks')->nullable();
            $table->timestamps();
            $table->unique(['vehicle_id', 'duty_date'], 'tms_duties_vehicle_day_unique');
            $table->index(['company_id', 'duty_date'], 'tms_duties_day_index');
        });

        Schema::table('tms_trips', function (Blueprint $table): void {
            $table->timestamp('planned_end_at')->nullable()->change();
            $table->foreignUlid('duty_id')->nullable()->after('driver_id')->constrained('tms_duties')->nullOnDelete();
            $table->ulid('start_photo_id')->nullable()->after('start_km');
            $table->ulid('end_photo_id')->nullable()->after('end_km');
        });

        // A vehicle's own driver: the driver who has it among his usual vehicles (the first, by name).
        foreach (DB::table('tms_driver_vehicles as dv')->join('tms_drivers as d', 'd.id', '=', 'dv.driver_id')->orderBy('d.name')->get(['dv.vehicle_id', 'dv.driver_id']) as $link) {
            DB::table('tms_vehicles')->where('id', $link->vehicle_id)->whereNull('driver_id')->update(['driver_id' => $link->driver_id]);
        }
    }

    public function down(): void
    {
        Schema::table('tms_trips', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('duty_id');
            $table->dropColumn(['start_photo_id', 'end_photo_id']);
        });
        Schema::dropIfExists('tms_duties');
        Schema::table('tms_settings', fn (Blueprint $t) => $t->dropColumn(['night_mode', 'night_rate', 'holiday_mode', 'holiday_rate']));
        Schema::table('tms_drivers', fn (Blueprint $t) => $t->dropColumn('holiday_pay'));
        Schema::table('tms_vehicles', fn (Blueprint $t) => $t->dropConstrainedForeignId('driver_id'));
    }
};
