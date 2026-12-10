<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Post-Budget from an approved Pre-Budget (user, 2026-12-07): a post-budget
 * now starts from the approved pre-budget it follows — its contract, buyer,
 * styles, jobs and each head's USD — and keeps the link (one post-budget per
 * pre-budget; the later Pre vs Post comparison reads it). A post-budget typed
 * by hand has none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('psb_budgets', function (Blueprint $table): void {
            $table->foreignUlid('pre_budget_id')->nullable()->after('parent_id')->constrained('pb_budgets')->nullOnDelete();
            $table->string('pre_budget_no', 60)->nullable()->after('pre_budget_id');
            $table->index(['company_id', 'pre_budget_id']);
        });
    }

    public function down(): void
    {
        Schema::table('psb_budgets', function (Blueprint $table): void {
            $table->dropIndex(['company_id', 'pre_budget_id']);
            $table->dropConstrainedForeignId('pre_budget_id');
            $table->dropColumn('pre_budget_no');
        });
    }
};
