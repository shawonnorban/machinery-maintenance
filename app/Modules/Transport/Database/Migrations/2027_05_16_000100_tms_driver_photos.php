<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A driver's own photo and a photo of his driving licence (user, 2026-12-02):
 * taken on the web's Drivers screen or by the driver in the app (Account).
 * The photo is also his face in Chat when he has no HR photo (a rental
 * driver never has one).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tms_drivers', function (Blueprint $table): void {
            $table->ulid('photo_id')->nullable()->after('licence_expiry');
            $table->ulid('licence_photo_id')->nullable()->after('photo_id');
        });
    }

    public function down(): void
    {
        Schema::table('tms_drivers', fn (Blueprint $t) => $t->dropColumn(['photo_id', 'licence_photo_id']));
    }
};
