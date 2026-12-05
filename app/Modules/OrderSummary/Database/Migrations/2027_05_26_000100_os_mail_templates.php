<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Order Summary mail (user, 2026-12-05): every column may be mailed and each
 * mail has a template the admin designs (subject, message, order heading,
 * table parts, colour, signature) — `templates` holds the timed edit mail's
 * and the instant mail's (null = the built-in look). Budget Status is never
 * stored on an order, so `os_status_seen` keeps the last status each order
 * was seen with: a change found there is logged like an edit and mailed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('os_mail_settings', function (Blueprint $table): void {
            $table->json('templates')->nullable()->after('instant_columns');
        });
        Schema::create('os_status_seen', function (Blueprint $table): void {
            $table->foreignUlid('order_id')->primary()->constrained('os_orders')->cascadeOnDelete();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('status', 40)->nullable();
            $table->timestamp('seen_at')->nullable();
            $table->index('company_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('os_status_seen');
        Schema::table('os_mail_settings', fn (Blueprint $table) => $table->dropColumn('templates'));
    }
};
