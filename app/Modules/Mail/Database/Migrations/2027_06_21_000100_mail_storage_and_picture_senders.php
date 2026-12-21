<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mail (AnnotechERP 40), what the plan promised and was still missing (user,
 * 2026-12-21: "মেইল সিস্টেম কমপ্লিট কর").
 *
 * - mail_storage_limits: the most attachment space a company may keep here,
 *   set on the platform (plan §1, Storage). Over it, attachments are no
 *   longer brought in by themselves — they still open from the mail server
 *   when clicked — and the company's mail admins are told once.
 * - mail_picture_senders: "always show pictures from this sender" (plan §4.3),
 *   one person's own list: an address, or a whole domain as "@buyer.com".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_storage_limits', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            $table->unsignedInteger('limit_mb')->nullable(); // null: no limit
            $table->timestamp('warned_at')->nullable();
            $table->foreignUlid('set_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('mail_picture_senders', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('sender', 255); // lower case: "rafiq@buyer.com" or "@buyer.com"
            $table->timestamps();
            $table->unique(['user_id', 'sender']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_picture_senders');
        Schema::dropIfExists('mail_storage_limits');
    }
};
