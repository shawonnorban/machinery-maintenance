<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Transport (AnnotechERP 39) step 1 — the masters (plan 39/01 §7.1): vehicles
 * with their papers and tyres/batteries, company and rental drivers, rental
 * vendors and their contracts, destinations, the driver pay settings per
 * driver type, and the maintenance bills brought over from norbangroup-erp.
 * Trips, fuel and new maintenance come in later steps.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tms_vendors', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('code', 32);
            $table->string('name');
            $table->string('contact_person')->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('email')->nullable();
            $table->text('address')->nullable();
            $table->string('trade_license_no', 64)->nullable();
            $table->text('remarks')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'code'], 'tms_vendors_code_unique');
        });

        Schema::create('tms_destinations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('code', 32);
            $table->string('name');
            $table->text('address')->nullable();
            $table->decimal('distance_km', 8, 1)->nullable(); // one way, from the factory
            $table->text('remarks')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'code'], 'tms_destinations_code_unique');
        });

        Schema::create('tms_vehicles', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('reg_no', 32); // DM-GHA-22-1042, upper case
            $table->string('name');
            $table->string('category', 16); // JEEP SEDAN MICROBUS PICKUP BUS TRUCK COVERED_VAN MOTORCYCLE OTHER
            $table->string('ownership', 8)->default('OWN'); // OWN | RENTAL
            $table->foreignUlid('vendor_id')->nullable()->constrained('tms_vendors')->nullOnDelete();
            $table->foreignUlid('factory_id')->nullable()->constrained('factories')->nullOnDelete();
            $table->string('unit_label', 64)->nullable(); // the source's unit when no factory matched
            $table->unsignedSmallInteger('seats')->nullable();
            $table->unsignedSmallInteger('model_year')->nullable();
            $table->date('purchase_date')->nullable();
            $table->date('registration_date')->nullable();
            $table->unsignedInteger('engine_cc')->nullable();
            $table->string('fuel_type', 12)->nullable(); // OCTANE PETROL DIESEL CNG LPG ELECTRIC HYBRID
            $table->decimal('purchase_value', 14, 2)->nullable();
            $table->string('licence_class', 8)->default('LIGHT'); // LIGHT | MEDIUM | HEAVY — what the driver must hold
            $table->string('fine_payer', 8)->default('COMPANY'); // COMPANY | DRIVER | VENDOR (traffic fines; user 2026-12-02)
            $table->foreignUlid('assigned_employee_id')->nullable()->constrained('hr_employees')->nullOnDelete();
            $table->unsignedInteger('odometer_km')->nullable();
            $table->string('status', 12)->default('AVAILABLE'); // AVAILABLE MAINTENANCE INACTIVE DISPOSED
            $table->text('remarks')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'reg_no'], 'tms_vehicles_reg_unique');
        });

        Schema::create('tms_vehicle_papers', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('vehicle_id')->constrained('tms_vehicles')->cascadeOnDelete();
            $table->string('paper_type', 16); // REGISTRATION FITNESS TAX_TOKEN INSURANCE ROUTE_PERMIT
            $table->string('reference_no', 64)->nullable();
            $table->date('issue_date')->nullable();
            $table->date('expiry_date')->nullable();
            $table->decimal('cost', 12, 2)->nullable();
            $table->boolean('is_current')->default(true); // a renewal adds a row; the old one stays as history
            $table->text('remarks')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['company_id', 'is_current', 'expiry_date'], 'tms_vehicle_papers_due_index');
        });

        Schema::create('tms_vehicle_components', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('vehicle_id')->constrained('tms_vehicles')->cascadeOnDelete();
            $table->string('kind', 8); // TYRE | BATTERY
            $table->string('serial_no', 64)->nullable();
            $table->string('brand', 64)->nullable();
            $table->string('position', 32)->nullable(); // front left, spare …
            $table->date('fitted_on');
            $table->unsignedInteger('fitted_km')->nullable();
            $table->unsignedInteger('replace_after_km')->nullable();
            $table->date('replace_by')->nullable();
            $table->date('removed_on')->nullable();
            $table->unsignedInteger('removed_km')->nullable();
            $table->decimal('cost', 12, 2)->nullable();
            $table->text('remarks')->nullable();
            $table->timestamps();
        });

        Schema::create('tms_drivers', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('driver_type', 8); // COMPANY (an HR employee) | RENTAL (the vendor's)
            $table->foreignUlid('employee_id')->nullable()->constrained('hr_employees')->nullOnDelete();
            $table->foreignUlid('vendor_id')->nullable()->constrained('tms_vendors')->nullOnDelete();
            $table->string('driver_code', 32); // the employee code, or RD-0001 for a rental driver (the app login)
            $table->string('name');
            $table->string('phone', 32)->nullable();
            $table->string('nid', 32)->nullable();
            $table->string('licence_no', 64)->nullable();
            $table->string('licence_class', 8)->nullable(); // LIGHT | MEDIUM | HEAVY
            $table->date('licence_expiry')->nullable();
            $table->text('remarks')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'driver_code'], 'tms_drivers_code_unique');
        });

        Schema::create('tms_driver_vehicles', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('driver_id')->constrained('tms_drivers')->cascadeOnDelete();
            $table->foreignUlid('vehicle_id')->constrained('tms_vehicles')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['driver_id', 'vehicle_id'], 'tms_driver_vehicles_unique');
        });

        Schema::create('tms_rental_contracts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('contract_no', 32); // RC-0001
            $table->foreignUlid('vendor_id')->constrained('tms_vendors')->restrictOnDelete();
            $table->foreignUlid('vehicle_id')->nullable()->constrained('tms_vehicles')->nullOnDelete();
            $table->string('billing_type', 8); // KM | DAY | MONTHLY | TRIP — the user picks (2026-12-02)
            $table->decimal('rate', 12, 2)->nullable(); // per km / day / trip
            $table->decimal('monthly_amount', 12, 2)->nullable();
            $table->unsignedInteger('km_limit')->nullable(); // monthly: km included
            $table->decimal('extra_km_rate', 12, 2)->nullable();
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->text('remarks')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'contract_no'], 'tms_rental_contracts_no_unique');
        });

        Schema::create('tms_settings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('factory_id')->nullable()->constrained('factories')->nullOnDelete(); // null = every factory
            $table->string('driver_type', 8); // COMPANY | RENTAL — limits and rates differ (user 2026-12-02)
            $table->date('effective_from');
            $table->time('duty_start');
            $table->time('duty_end');
            $table->time('night_bill_after');
            $table->decimal('night_bill_amount', 10, 2)->default(0);
            $table->decimal('holiday_duty_amount', 10, 2)->default(0);
            $table->decimal('ot_rate', 10, 2)->default(0); // per hour
            $table->decimal('duty_limit_hours', 4, 1)->default(12); // warn above, never block
            $table->text('remarks')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('tms_maintenance_bills', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('vehicle_id')->constrained('tms_vehicles')->cascadeOnDelete();
            $table->string('bill_no', 64);
            $table->date('bill_date');
            $table->string('month_of', 16)->nullable(); // May-2026, as the source wrote it
            $table->string('workshop_name')->nullable();
            $table->string('paid_by', 16)->default('COMPANY');
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->string('source', 8)->default('IMPORT'); // IMPORT | MANUAL
            $table->text('remarks')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'vehicle_id', 'bill_no', 'bill_date'], 'tms_maintenance_bills_unique');
            $table->index(['company_id', 'bill_date'], 'tms_maintenance_bills_date_index');
        });

        Schema::create('tms_maintenance_bill_lines', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('bill_id')->constrained('tms_maintenance_bills')->cascadeOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->string('item_name');
            $table->decimal('quantity', 12, 3)->nullable();
            $table->string('unit', 16)->nullable(); // a units_of_measure code, or the source's own word (Wheel, Point …)
            $table->decimal('amount', 14, 2)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['tms_maintenance_bill_lines', 'tms_maintenance_bills', 'tms_settings', 'tms_rental_contracts', 'tms_driver_vehicles', 'tms_drivers', 'tms_vehicle_components', 'tms_vehicle_papers', 'tms_vehicles', 'tms_destinations', 'tms_vendors'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
