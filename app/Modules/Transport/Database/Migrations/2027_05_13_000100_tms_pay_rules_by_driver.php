<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Drivers' pay as Norban pays it (user, 2026-12-02, second correction):
 *  - company driver: no night bill any more — OT from the end of the duty
 *    time, a fixed amount or by the km; holiday pay a fixed amount or by the
 *    km; nothing else on a trip besides the salary;
 *  - rental driver: OT from the end of the duty time (not before it starts),
 *    by the hour (or a fixed amount); the vendor's bill stays by the day's km;
 *    holiday pay only where it is given;
 *  - the way (fixed / hour / km) and the rate can be set for each driver; a
 *    driver without his own takes the setting's for his type.
 * Settings gain the OT way and fixed amount; `ot_rate` / `holiday_rate` are
 * per hour or per km by the way. The night columns stay for history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tms_settings', function (Blueprint $table): void {
            $table->string('ot_mode', 8)->default('HOURLY')->after('holiday_rate'); // FIXED | HOURLY | KM
            $table->decimal('ot_amount', 10, 2)->default(0)->after('ot_mode'); // the fixed OT a day
        });
        Schema::table('tms_settings', function (Blueprint $table): void {
            $table->time('night_bill_after')->nullable()->change();
        });
        Schema::table('tms_drivers', function (Blueprint $table): void {
            $table->string('holiday_mode', 8)->nullable()->after('holiday_pay'); // null = the setting's
            $table->decimal('holiday_rate', 10, 2)->nullable()->after('holiday_mode'); // amount (fixed) or per hour / km
            $table->string('ot_mode', 8)->nullable()->after('holiday_rate'); // NONE | FIXED | HOURLY | KM; null = the setting's
            $table->decimal('ot_rate', 10, 2)->nullable()->after('ot_mode');
        });

        // A company setting's night bill becomes its OT: the same way and amount, now from the end of the duty.
        DB::table('tms_settings')->where('driver_type', 'COMPANY')->update([
            'ot_mode' => DB::raw("case when night_mode = 'HOURLY' then 'HOURLY' else 'FIXED' end"),
            'ot_amount' => DB::raw('night_bill_amount'),
            'ot_rate' => DB::raw("case when night_mode = 'HOURLY' then night_rate else ot_rate end"),
        ]);
    }

    public function down(): void
    {
        Schema::table('tms_drivers', fn (Blueprint $t) => $t->dropColumn(['holiday_mode', 'holiday_rate', 'ot_mode', 'ot_rate']));
        Schema::table('tms_settings', fn (Blueprint $t) => $t->dropColumn(['ot_mode', 'ot_amount']));
    }
};
