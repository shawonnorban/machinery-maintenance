<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Transport (AnnotechERP 39) — the rest of step 3 (plan 39/01 §9 #5, #7):
 *  - a driver's cash advance: given (ADV-2612-0001), spent — the fuel fills
 *    and trip expenses he paid from it are ticked onto it, other spending is
 *    written as lines with a receipt — then settled: what is left comes back,
 *    or what he spent over it is paid to him. The costs themselves stay on
 *    their own records (fuel, trip expense), so nothing counts twice;
 *  - an odometer change: when a meter is replaced its reading drops, which
 *    every km check would refuse. The old meter's last reading and the new
 *    one's first are written and approved; then the vehicle reads from the
 *    new meter, and the fills before it are no longer compared with.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tms_advances', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('advance_no', 32); // ADV-2612-0001
            $table->foreignUlid('driver_id')->constrained('tms_drivers')->restrictOnDelete();
            $table->foreignUlid('vehicle_id')->nullable()->constrained('tms_vehicles')->nullOnDelete();
            $table->date('given_on');
            $table->decimal('amount', 12, 2);
            $table->string('purpose')->nullable();
            $table->string('payment_method', 16)->default('CASH'); // CASH BKASH NAGAD BANK
            $table->string('payment_ref', 64)->nullable();
            $table->string('status', 8)->default('OPEN'); // OPEN | SETTLED
            $table->decimal('spent', 12, 2)->default(0); // kept when settled
            $table->decimal('balance', 12, 2)->default(0); // + the driver gave back, − paid to the driver
            $table->date('settled_on')->nullable();
            $table->foreignUlid('settled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('settle_note')->nullable();
            $table->text('remarks')->nullable();
            $table->foreignUlid('given_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'advance_no'], 'tms_advances_no_unique');
            $table->index(['driver_id', 'status'], 'tms_advances_driver_index');
        });

        // Spending that is no fuel fill and no trip expense: food on a long trip, a repair on the road …
        Schema::create('tms_advance_lines', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('advance_id')->constrained('tms_advances')->cascadeOnDelete();
            $table->date('spent_on');
            $table->string('kind', 12); // FOOD REPAIR WASH OTHER
            $table->decimal('amount', 12, 2);
            $table->string('note')->nullable();
            $table->ulid('receipt_photo_id')->nullable();
            $table->timestamps();
        });

        Schema::table('tms_fuel_entries', function (Blueprint $table): void {
            $table->foreignUlid('advance_id')->nullable()->after('driver_id')->constrained('tms_advances')->nullOnDelete();
        });
        Schema::table('tms_trip_expenses', function (Blueprint $table): void {
            $table->foreignUlid('advance_id')->nullable()->after('trip_id')->constrained('tms_advances')->nullOnDelete();
        });

        Schema::create('tms_meter_changes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('vehicle_id')->constrained('tms_vehicles')->restrictOnDelete();
            $table->timestamp('changed_at');
            $table->unsignedInteger('old_end_km'); // the old meter's last reading
            $table->unsignedInteger('new_start_km'); // the new meter's first
            $table->string('reason');
            $table->ulid('photo_id')->nullable(); // the new meter
            $table->string('status', 8)->default('PENDING'); // PENDING APPROVED REJECTED
            $table->foreignUlid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();
            $table->index(['vehicle_id', 'status', 'changed_at'], 'tms_meter_changes_vehicle_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tms_meter_changes');
        Schema::table('tms_trip_expenses', fn (Blueprint $t) => $t->dropConstrainedForeignId('advance_id'));
        Schema::table('tms_fuel_entries', fn (Blueprint $t) => $t->dropConstrainedForeignId('advance_id'));
        Schema::dropIfExists('tms_advance_lines');
        Schema::dropIfExists('tms_advances');
    }
};
