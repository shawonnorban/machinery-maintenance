<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Corrections in Transport (user, 2026-12-03): a wrong entry is corrected or
 * cancelled while it is still Transport's, with the reason; once handed over
 * (posted, approved, paid) it is first taken back. Every correction keeps who,
 * when, why and each field's old and new value here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tms_corrections', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('entity', 16); // BILL JOB TRIP DUTY RENTAL_BILL DRIVER_PAY ADVANCE
            $table->ulid('entity_id');
            $table->string('ref', 64)->nullable(); // its number, for reading the log
            $table->string('action', 16); // EDIT CANCEL REOPEN
            $table->text('reason');
            $table->json('changes')->nullable(); // {field: [old, new]}
            $table->foreignUlid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index(['company_id', 'entity', 'entity_id'], 'tms_corrections_entity_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tms_corrections');
    }
};
