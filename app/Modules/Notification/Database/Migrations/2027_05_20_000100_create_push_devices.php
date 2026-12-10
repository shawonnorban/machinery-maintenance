<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The phones the app is signed in on (user, 2026-12-03: every notification to
 * the phone, as a push through Firebase Cloud Messaging). One row per phone
 * token: kept on sign-in, removed on sign-out or when FCM says it is gone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_devices', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->nullable()->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('token');
            $table->string('token_hash', 64)->unique();
            $table->string('platform', 12)->default('android');
            $table->string('app_version', 16)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'company_id'], 'push_devices_user_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_devices');
    }
};
