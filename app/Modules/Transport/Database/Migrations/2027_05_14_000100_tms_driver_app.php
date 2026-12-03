<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Transport (AnnotechERP 39) step 4, part 1 — the drivers' app (plan §11):
 * a driver signs in with the Company Code, his driver ID (the HR employee
 * code for a company driver, RD-0007 for a rental one) and a PIN Transport
 * gives him. Behind it is a login of his own holding only the Driver role —
 * a company driver's existing login when he has one — so his token opens his
 * own trips and nothing else (`tms_driver_id` on the token).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tms_drivers', function (Blueprint $table): void {
            $table->foreignUlid('user_id')->nullable()->after('employee_id')->constrained('users')->nullOnDelete();
            $table->string('pin_hash')->nullable();
            $table->boolean('pin_default')->default(true); // given by Transport, not yet changed by him
            $table->timestamp('pin_set_at')->nullable();
        });
        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->ulid('tms_driver_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', fn (Blueprint $t) => $t->dropColumn('tms_driver_id'));
        Schema::table('tms_drivers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('user_id');
            $table->dropColumn(['pin_hash', 'pin_default', 'pin_set_at']);
        });
    }
};
