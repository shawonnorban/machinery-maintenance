<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The driver accepts the trip he is given (user, 2026-12-03: an employee asks
 * from the app, the driver accepts, then starts and ends it). Starting a trip
 * not yet accepted accepts it too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tms_trips', function (Blueprint $table): void {
            $table->timestamp('accepted_at')->nullable()->after('status');
            $table->foreignUlid('accepted_by')->nullable()->after('accepted_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tms_trips', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('accepted_by');
            $table->dropColumn('accepted_at');
        });
    }
};
