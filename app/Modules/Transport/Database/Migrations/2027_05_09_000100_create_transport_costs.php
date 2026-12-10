<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Transport (AnnotechERP 39) step 3 — costs (plan 39/01 §14):
 *  - fuel fills, each with its odometer, and the km a litre gave since the
 *    last fill against the vehicle's norm;
 *  - maintenance: a job opened takes the vehicle out of service (the source
 *    never did, §3 #5) until it is closed with its bill; the bills brought
 *    over from norbangroup-erp are closed jobs of the same table; service
 *    plans (every so many km or days) say what falls due;
 *  - traffic fines, charged to the party fixed on the vehicle;
 *  - the rental vendor's monthly bill, worked out from the contract's billing
 *    type and the daily duties, less the fines the vendor pays;
 *  - each driver's monthly pay — night bill, holiday pay, OT — approved, and
 *    paid to a rental driver apart from the vendor's bill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tms_vehicles', function (Blueprint $table): void {
            $table->decimal('km_per_litre_norm', 6, 2)->nullable()->after('odometer_km'); // below it a fill is flagged
        });

        Schema::create('tms_fuel_entries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('vehicle_id')->constrained('tms_vehicles')->restrictOnDelete();
            $table->foreignUlid('driver_id')->nullable()->constrained('tms_drivers')->nullOnDelete();
            $table->timestamp('filled_at');
            $table->unsignedInteger('odometer_km');
            $table->decimal('litres', 8, 2);
            $table->decimal('unit_price', 8, 2);
            $table->decimal('amount', 10, 2);
            $table->string('fuel_type', 12)->nullable();
            $table->string('station')->nullable();
            $table->ulid('receipt_photo_id')->nullable();
            $table->unsignedInteger('km_since')->nullable(); // since the vehicle's previous fill
            $table->decimal('km_per_litre', 6, 2)->nullable();
            $table->boolean('low')->default(false); // below the vehicle's norm
            $table->text('remarks')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['vehicle_id', 'filled_at'], 'tms_fuel_vehicle_index');
        });

        Schema::create('tms_service_plans', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('vehicle_id')->constrained('tms_vehicles')->cascadeOnDelete();
            $table->string('name'); // Engine oil, Brake service …
            $table->unsignedInteger('every_km')->nullable();
            $table->unsignedSmallInteger('every_days')->nullable();
            $table->unsignedInteger('last_km')->nullable();
            $table->date('last_on')->nullable();
            $table->text('remarks')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        // A maintenance job: the imported bills are closed jobs; a new one is opened, then closed with its bill.
        Schema::table('tms_maintenance_bills', function (Blueprint $table): void {
            $table->string('job_no', 32)->nullable()->after('vehicle_id'); // MT-2612-0001
            $table->string('kind', 12)->default('OTHER')->after('job_no'); // PREVENTIVE BREAKDOWN OTHER
            $table->string('status', 8)->default('CLOSED')->after('kind'); // OPEN | CLOSED
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedInteger('odometer_km')->nullable();
            $table->text('problem')->nullable();
            $table->foreignUlid('service_plan_id')->nullable()->constrained('tms_service_plans')->nullOnDelete();
            $table->foreignUlid('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('closed_by')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::table('tms_maintenance_bills', function (Blueprint $table): void {
            $table->string('bill_no', 64)->nullable()->change();
            $table->date('bill_date')->nullable()->change();
        });

        Schema::create('tms_fines', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('case_no', 64);
            $table->foreignUlid('vehicle_id')->constrained('tms_vehicles')->restrictOnDelete();
            $table->foreignUlid('driver_id')->nullable()->constrained('tms_drivers')->nullOnDelete();
            $table->date('case_date');
            $table->string('reason');
            $table->decimal('amount', 10, 2);
            $table->string('payer', 8); // COMPANY | DRIVER | VENDOR — from the vehicle (user, 2026-12-02)
            $table->string('documents_held')->nullable(); // the papers the police kept
            $table->string('status', 8)->default('UNPAID'); // UNPAID | PAID
            $table->date('paid_on')->nullable();
            $table->foreignUlid('rental_bill_id')->nullable(); // the vendor's bill it was taken off
            $table->text('remarks')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'case_no'], 'tms_fines_case_unique');
        });

        Schema::create('tms_rental_bills', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('bill_no', 32); // RB-2612-0001
            $table->foreignUlid('contract_id')->constrained('tms_rental_contracts')->restrictOnDelete();
            $table->foreignUlid('vendor_id')->constrained('tms_vendors')->restrictOnDelete();
            $table->foreignUlid('vehicle_id')->nullable()->constrained('tms_vehicles')->nullOnDelete();
            $table->string('month', 7); // 2026-12
            $table->string('billing_type', 8);
            $table->unsignedSmallInteger('days')->default(0);
            $table->unsignedInteger('km')->default(0);
            $table->unsignedSmallInteger('trips')->default(0);
            $table->decimal('base_amount', 12, 2)->default(0);
            $table->unsignedInteger('extra_km')->default(0);
            $table->decimal('extra_amount', 12, 2)->default(0);
            $table->decimal('fines', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->string('vendor_bill_no', 64)->nullable();
            $table->decimal('vendor_amount', 12, 2)->nullable();
            $table->string('status', 8)->default('DRAFT'); // DRAFT APPROVED PAID
            $table->foreignUlid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->date('paid_on')->nullable();
            $table->text('remarks')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'bill_no'], 'tms_rental_bills_no_unique');
            $table->unique(['contract_id', 'month'], 'tms_rental_bills_month_unique');
        });

        Schema::create('tms_driver_pays', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('driver_id')->constrained('tms_drivers')->restrictOnDelete();
            $table->string('month', 7);
            $table->unsignedSmallInteger('trips')->default(0);
            $table->unsignedSmallInteger('duties')->default(0);
            $table->decimal('night_bill', 10, 2)->default(0);
            $table->decimal('holiday_bill', 10, 2)->default(0);
            $table->unsignedInteger('ot_minutes')->default(0);
            $table->decimal('ot_amount', 10, 2)->default(0);
            $table->decimal('total', 10, 2)->default(0);
            $table->string('status', 8)->default('DRAFT'); // DRAFT APPROVED PAID
            $table->foreignUlid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->date('paid_on')->nullable();
            $table->string('payment_method', 16)->nullable(); // CASH BKASH NAGAD BANK — a rental driver is paid directly
            $table->string('payment_ref', 64)->nullable();
            $table->text('remarks')->nullable();
            $table->timestamps();
            $table->unique(['driver_id', 'month'], 'tms_driver_pays_month_unique');
        });
    }

    public function down(): void
    {
        foreach (['tms_driver_pays', 'tms_rental_bills', 'tms_fines'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('tms_maintenance_bills', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('service_plan_id');
            $table->dropConstrainedForeignId('opened_by');
            $table->dropConstrainedForeignId('closed_by');
            $table->dropColumn(['job_no', 'kind', 'status', 'opened_at', 'closed_at', 'odometer_km', 'problem']);
        });
        Schema::dropIfExists('tms_service_plans');
        Schema::dropIfExists('tms_fuel_entries');
        Schema::table('tms_vehicles', fn (Blueprint $t) => $t->dropColumn('km_per_litre_norm'));
    }
};
