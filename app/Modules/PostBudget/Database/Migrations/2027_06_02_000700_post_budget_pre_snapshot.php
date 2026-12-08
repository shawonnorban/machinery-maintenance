<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pre vs Post (AnnotechERP 41 step 5, user 2026-12-07): a post-budget keeps
 * its pre-budget's figures — each job's Qty, Value and every head's USD,
 * Accessories too, and the BOM's items — as they were when it was made (and
 * again when it follows a revise). The comparison reads them; the revise
 * works out what the pre-budget changed from them. Post-budgets already made
 * from a pre-budget get theirs now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('psb_budgets', function (Blueprint $table): void {
            $table->jsonb('pre_snapshot')->nullable()->after('pre_budget_no');
        });
        if (DB::table('psb_budgets')->whereNotNull('pre_budget_id')->exists()) {
            Artisan::call('postbudget:snapshot-pre');
        }
    }

    public function down(): void
    {
        Schema::table('psb_budgets', function (Blueprint $table): void {
            $table->dropColumn('pre_snapshot');
        });
    }
};
