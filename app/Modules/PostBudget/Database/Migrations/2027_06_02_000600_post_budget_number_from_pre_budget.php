<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A post-budget takes its pre-budget's number (user, 2026-12-07):
 * PB-CNA-1226-0006 → PSB-CNA-1226-0006. A deleted post-budget no longer
 * holds its number (the pre-budget may be made again), so the number is
 * unique among the budgets still there only. The post-budgets already made
 * from a pre-budget are renumbered (unless another budget has that number).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('psb_budgets', function ($table): void {
            $table->dropUnique(['company_id', 'budget_no', 'revision_no']);
        });
        DB::statement('create unique index psb_budgets_number_live on psb_budgets (company_id, budget_no, revision_no) where deleted_at is null');

        $rows = DB::table('psb_budgets as s')->join('pb_budgets as p', 'p.id', '=', 's.pre_budget_id')->whereNull('s.deleted_at')
            ->get(['s.id', 's.company_id', 's.budget_no', 's.revision_no', 'p.budget_no as pre_no']);
        foreach ($rows as $r) {
            $number = 'PSB-'.preg_replace('/^PB-/i', '', trim((string) $r->pre_no));
            if ($number === $r->budget_no || DB::table('psb_budgets')->where('company_id', $r->company_id)->where('budget_no', $number)->where('revision_no', $r->revision_no)->whereNull('deleted_at')->exists()) {
                continue;
            }
            DB::table('psb_budgets')->where('id', $r->id)->update(['budget_no' => $number]);
        }
        if ($rows->isNotEmpty()) {
            Artisan::call('postbudget:refresh-statement');
        }
    }

    public function down(): void
    {
        DB::statement('drop index if exists psb_budgets_number_live');
        Schema::table('psb_budgets', function ($table): void {
            $table->unique(['company_id', 'budget_no', 'revision_no']);
        });
    }
};
