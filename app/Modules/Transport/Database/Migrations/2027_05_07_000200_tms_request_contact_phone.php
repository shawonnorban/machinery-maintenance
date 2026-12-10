<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Transport step 2, as Norban does it today (user, 2026-12-02, the "NFL HO
 * Mer For Factory" WhatsApp group): each person is picked up at his own
 * point and the driver calls him — so a request carries the phone to call.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tms_requests', function (Blueprint $table): void {
            $table->string('contact_phone', 32)->nullable()->after('employee_id');
        });
    }

    public function down(): void
    {
        Schema::table('tms_requests', function (Blueprint $table): void {
            $table->dropColumn('contact_phone');
        });
    }
};
