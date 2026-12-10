<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A period's one-off allowance or deduction may be filed against the HR
 * employee as well as against his login (AnnotechERP 39, step 5): Transport
 * sends a company driver's monthly night bill and holiday pay, and a traffic
 * fine he pays, to Payroll — and most drivers have no login. `source` and
 * `source_ref` say which system sent a line (TRANSPORT + the driver pay or
 * fine), so sending again replaces it rather than adding a second.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['hr_allowances', 'hr_deductions'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->ulid('user_id')->nullable()->change();
                $table->foreignUlid('employee_id')->nullable()->after('user_id')->constrained('hr_employees')->cascadeOnDelete();
                $table->string('source', 16)->nullable()->after('amount'); // TRANSPORT …; null = entered in Payroll
                $table->string('source_ref', 64)->nullable()->after('source');
                $table->index(['pay_period_id', 'employee_id']);
            });
        }
    }

    public function down(): void
    {
        foreach (['hr_allowances', 'hr_deductions'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->dropIndex("{$name}_pay_period_id_employee_id_index");
                $table->dropConstrainedForeignId('employee_id');
                $table->dropColumn(['source', 'source_ref']);
            });
        }
    }
};
