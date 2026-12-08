<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Job No missing in the Pre-Budget (AnnotechERP 41 step 5b, user
 * 2026-12-07): a pre-budget is often made with styles only — the Job No comes
 * after the order — while issue goes by job, and one job holds several
 * styles. A post-budget job keeps its styles (a list; `style` keeps them
 * joined for every screen that shows it) and the pre-budget rows it came from
 * (`pre_keys`, a style each), which Pre vs Post and the revise match through.
 * `job_writes`: the Job Nos this post-budget wrote back into the pre-budget's
 * requisitions (requisition id => Job No), so a later change of the Job No
 * moves only those. The pre figures already kept are taken again by style and
 * the jobs linked to them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('psb_budget_jobs', function (Blueprint $table): void {
            $table->jsonb('styles')->nullable()->after('style');
            $table->jsonb('pre_keys')->nullable()->after('styles');
        });
        Schema::table('psb_budgets', function (Blueprint $table): void {
            $table->jsonb('job_writes')->nullable()->after('pre_snapshot');
        });
        DB::statement("update psb_budget_jobs set styles = jsonb_build_array(style) where style is not null and trim(style) <> ''");
        if (DB::table('psb_budgets')->whereNotNull('pre_budget_id')->exists()) {
            Artisan::call('postbudget:snapshot-pre', ['--all' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('psb_budgets', function (Blueprint $table): void {
            $table->dropColumn('job_writes');
        });
        Schema::table('psb_budget_jobs', function (Blueprint $table): void {
            $table->dropColumn(['styles', 'pre_keys']);
        });
    }
};
