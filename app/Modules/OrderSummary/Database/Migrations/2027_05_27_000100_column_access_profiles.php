<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Column Access profiles (user, 2026-12-05): merchandisers of one team may
 * see or edit different columns. A profile names, for one sheet (os = Order
 * Summary, ds = Dev Sample Status), groups and columns that are hidden,
 * view-only or editable (anything not named stays editable); each person
 * holds at most one profile per sheet, given in Merchandising Team. Team and
 * department heads and admins are never limited; without a profile the
 * Column Setup role grants apply as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('os_column_profiles', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('sheet', 4); // os | ds
            $table->string('name', 80);
            $table->json('grants')->nullable(); // {"groups": {code: level}, "columns": {key: level}}
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'sheet', 'name']);
        });
        Schema::create('os_column_profile_users', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('sheet', 4);
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('profile_id')->constrained('os_column_profiles')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'sheet', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('os_column_profile_users');
        Schema::dropIfExists('os_column_profiles');
    }
};
