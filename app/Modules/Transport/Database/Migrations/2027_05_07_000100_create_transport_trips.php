<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Transport (AnnotechERP 39) step 2 — requests and trips (plan 39/01 §7.2,
 * §10.1). An employee raises a request; the Transport admin approves it by
 * giving a vehicle and a driver — that is a trip, which may carry several
 * requests of the same day and destination. The driver starts and ends the
 * trip with the odometer; the trip then holds the driver's night bill,
 * holiday duty bill and OT as worked out under the driver type's setting.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tms_trips', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('trip_no', 32); // TP-2612-0001
            $table->foreignUlid('vehicle_id')->constrained('tms_vehicles')->restrictOnDelete();
            $table->foreignUlid('driver_id')->constrained('tms_drivers')->restrictOnDelete();
            $table->string('kind', 8)->default('REQUEST'); // REQUEST (step 2) | ROUTE (staff bus, step 3)
            $table->string('destination')->nullable(); // where it goes, for lists and the schedule
            $table->timestamp('planned_start_at');
            $table->timestamp('planned_end_at');
            $table->unsignedSmallInteger('passengers')->default(0);
            $table->string('status', 12)->default('SCHEDULED'); // SCHEDULED STARTED COMPLETED CANCELLED
            $table->unsignedInteger('start_km')->nullable();
            $table->unsignedInteger('end_km')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->foreignUlid('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('warnings')->nullable(); // what the admin was warned of and went ahead with
            // The driver's pay for the trip, worked out when it ends (TripPay).
            $table->string('driver_type', 8)->nullable();
            $table->foreignUlid('setting_id')->nullable()->constrained('tms_settings')->nullOnDelete();
            $table->boolean('holiday')->default(false);
            $table->unsignedInteger('duty_minutes')->default(0);
            $table->decimal('night_bill', 10, 2)->default(0);
            $table->decimal('holiday_bill', 10, 2)->default(0);
            $table->unsignedInteger('ot_minutes')->default(0);
            $table->decimal('ot_amount', 10, 2)->default(0);
            $table->decimal('pay_total', 10, 2)->default(0);
            $table->text('cancel_reason')->nullable();
            $table->text('remarks')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'trip_no'], 'tms_trips_no_unique');
            $table->index(['company_id', 'planned_start_at'], 'tms_trips_start_index');
            $table->index(['vehicle_id', 'status'], 'tms_trips_vehicle_index');
            $table->index(['driver_id', 'status'], 'tms_trips_driver_index');
        });

        Schema::create('tms_requests', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('request_no', 32); // TR-2612-0001
            $table->foreignUlid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('employee_id')->nullable()->constrained('hr_employees')->nullOnDelete();
            $table->foreignUlid('from_destination_id')->nullable()->constrained('tms_destinations')->nullOnDelete();
            $table->string('from_place')->nullable();
            $table->foreignUlid('to_destination_id')->nullable()->constrained('tms_destinations')->nullOnDelete();
            $table->string('to_place')->nullable();
            $table->string('trip_kind', 8)->default('ONE_WAY'); // ONE_WAY | ROUND
            $table->timestamp('depart_at');
            $table->timestamp('return_at')->nullable();
            $table->unsignedSmallInteger('passengers')->default(1);
            $table->text('purpose');
            $table->text('remarks')->nullable();
            $table->string('status', 12)->default('PENDING'); // PENDING ASSIGNED IN_PROGRESS COMPLETED REJECTED CANCELLED NO_SHOW
            $table->foreignUlid('trip_id')->nullable()->constrained('tms_trips')->nullOnDelete();
            $table->foreignUlid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('reason')->nullable(); // why rejected or cancelled
            $table->timestamps();
            $table->unique(['company_id', 'request_no'], 'tms_requests_no_unique');
            $table->index(['company_id', 'status', 'depart_at'], 'tms_requests_status_index');
        });

        Schema::create('tms_request_passengers', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('request_id')->constrained('tms_requests')->cascadeOnDelete();
            $table->foreignUlid('employee_id')->nullable()->constrained('hr_employees')->nullOnDelete();
            $table->string('name');
            $table->string('phone', 32)->nullable();
            $table->timestamps();
        });

        Schema::create('tms_trip_expenses', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('trip_id')->constrained('tms_trips')->cascadeOnDelete();
            $table->string('kind', 8); // TOLL PARKING FERRY FUEL OTHER
            $table->decimal('amount', 10, 2);
            $table->string('note')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['tms_trip_expenses', 'tms_request_passengers', 'tms_requests', 'tms_trips'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
