<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A post-budget follows its pre-budget's revise (AnnotechERP 41 step 6, user
 * 2026-12-07). Revising keeps the post-budget as it was — its revision, the
 * pre-budget revision it followed, each job with its styles, Qty, Value and
 * every head's USD, and the totals — one row per revision left behind, for
 * the budget's Revisions view. The post-budget itself (and its issues) goes
 * on as the new revision.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('psb_revisions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('budget_id')->constrained('psb_budgets')->cascadeOnDelete();
            $table->unsignedInteger('revision_no');
            $table->string('label', 60);
            $table->string('pre_budget_no', 60)->nullable();
            $table->jsonb('snapshot');
            $table->foreignUlid('revised_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revised_at');
            $table->timestamps();
            $table->unique(['budget_id', 'revision_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('psb_revisions');
    }
};
