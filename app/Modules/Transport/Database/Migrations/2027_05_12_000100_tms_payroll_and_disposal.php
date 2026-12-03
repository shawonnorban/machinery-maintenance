<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Transport (AnnotechERP 39) step 5:
 *  - a company driver's approved monthly pay, and a traffic fine he pays, go
 *    to HR Payroll as an allowance / a deduction of the month's pay period;
 *    when and to which period is kept, and sending again replaces the lines;
 *  - a vehicle's life: its useful years and what it is worth at the end give
 *    the yearly depreciation the cost reports count (cost per km with the
 *    vehicle's own cost), and selling or scrapping it closes the vehicle
 *    (DISPOSED, the day and the price) — it can no longer be picked.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['tms_driver_pays', 'tms_fines'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->foreignUlid('pay_period_id')->nullable()->constrained('hr_pay_periods')->nullOnDelete();
                $table->timestamp('payroll_sent_at')->nullable();
            });
        }
        Schema::table('tms_vehicles', function (Blueprint $table): void {
            $table->unsignedTinyInteger('useful_life_years')->nullable()->after('purchase_value');
            $table->decimal('salvage_value', 14, 2)->nullable()->after('useful_life_years');
            $table->date('disposed_on')->nullable();
            $table->string('disposal_kind', 8)->nullable(); // SOLD | SCRAPPED
            $table->decimal('disposal_value', 14, 2)->nullable();
            $table->text('disposal_note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tms_vehicles', fn (Blueprint $t) => $t->dropColumn(['useful_life_years', 'salvage_value', 'disposed_on', 'disposal_kind', 'disposal_value', 'disposal_note']));
        foreach (['tms_fines', 'tms_driver_pays'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('pay_period_id');
                $table->dropColumn('payroll_sent_at');
            });
        }
    }
};
