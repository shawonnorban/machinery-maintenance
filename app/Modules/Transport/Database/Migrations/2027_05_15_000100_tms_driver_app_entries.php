<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Transport (AnnotechERP 39) step 4, part 2 — what a driver enters in the app
 * (plan §11.2): a trip expense with its receipt photo, a fuel fill, a
 * breakdown with a photo of the trouble. Each carries the phone's own id for
 * it (`client_ref`): an entry kept on a phone with no network and sent again
 * after an answer was lost is taken once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tms_trip_expenses', function (Blueprint $table): void {
            $table->ulid('receipt_photo_id')->nullable()->after('note');
            $table->string('client_ref', 64)->nullable();
            $table->unique(['company_id', 'client_ref'], 'tms_trip_expenses_client_unique');
        });
        Schema::table('tms_fuel_entries', function (Blueprint $table): void {
            $table->string('client_ref', 64)->nullable();
            $table->unique(['company_id', 'client_ref'], 'tms_fuel_client_unique');
        });
        Schema::table('tms_maintenance_bills', function (Blueprint $table): void {
            $table->ulid('photo_id')->nullable(); // the trouble, from the driver's phone
            $table->string('client_ref', 64)->nullable();
            $table->unique(['company_id', 'client_ref'], 'tms_maintenance_client_unique');
        });
    }

    public function down(): void
    {
        Schema::table('tms_maintenance_bills', function (Blueprint $table): void {
            $table->dropUnique('tms_maintenance_client_unique');
            $table->dropColumn(['photo_id', 'client_ref']);
        });
        Schema::table('tms_fuel_entries', function (Blueprint $table): void {
            $table->dropUnique('tms_fuel_client_unique');
            $table->dropColumn('client_ref');
        });
        Schema::table('tms_trip_expenses', function (Blueprint $table): void {
            $table->dropUnique('tms_trip_expenses_client_unique');
            $table->dropColumn(['receipt_photo_id', 'client_ref']);
        });
    }
};
