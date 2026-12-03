<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Maintenance bills posted to Accounts (user, 2026-12-03): posting a bill is
 * handing it to Accounts — Transport's work on it ends there; the rest is
 * Accounts' on its own page. So a bill is Not posted or Posted, posted on a
 * posting list (POST-2612-0001) with its date, printed to go with the bills.
 * `voucher_no` / `voucher_id` are for Accounts' side later. Every posting and
 * every undo is logged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tms_bill_postings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('posting_no', 32); // POST-2612-0001
            $table->date('posted_on');
            $table->text('note')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'posting_no'], 'tms_bill_postings_no_unique');
        });

        Schema::table('tms_maintenance_bills', function (Blueprint $table): void {
            $table->string('posting_status', 8)->default('NONE'); // NONE | POSTED
            $table->foreignUlid('posting_id')->nullable()->constrained('tms_bill_postings')->nullOnDelete();
            $table->date('posted_on')->nullable();
            $table->foreignUlid('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('voucher_no', 64)->nullable(); // Accounts' side, later
            $table->ulid('voucher_id')->nullable();
            $table->index(['company_id', 'posting_status'], 'tms_bills_posting_index');
        });

        Schema::create('tms_bill_posting_logs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('bill_id')->constrained('tms_maintenance_bills')->cascadeOnDelete();
            $table->string('action', 16); // POSTED | POSTED_UNDONE
            $table->date('on_date')->nullable();
            $table->foreignUlid('posting_id')->nullable()->constrained('tms_bill_postings')->nullOnDelete();
            $table->text('note')->nullable();
            $table->foreignUlid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index('bill_id', 'tms_bill_posting_logs_bill_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tms_bill_posting_logs');
        Schema::table('tms_maintenance_bills', function (Blueprint $table): void {
            $table->dropIndex('tms_bills_posting_index');
            $table->dropConstrainedForeignId('posting_id');
            $table->dropConstrainedForeignId('posted_by');
            $table->dropColumn(['posting_status', 'posted_on', 'voucher_no', 'voucher_id']);
        });
        Schema::dropIfExists('tms_bill_postings');
    }
};
