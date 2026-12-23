<?php

declare(strict_types=1);

use App\Modules\PostBudget\Support\Heads;
use App\Modules\PostBudget\Support\StyleRows;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each style of a job with its own Qty, Value and head USD (AnnotechERP 41,
 * user 2026-12-23): a job with several styles shows a row per style and the
 * job's total under them. `style_rows` keeps the split (null = one style, the
 * job is the row); the job keeps the totals. Jobs already holding several
 * pre-budget styles are split by their pre-budget figures, the difference
 * from the job's own on the style with the largest Value.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('psb_budget_jobs', function (Blueprint $table): void {
            $table->jsonb('style_rows')->nullable()->after('pre_keys');
        });
        $jobs = DB::table('psb_budget_jobs as j')->join('psb_budgets as b', 'b.id', '=', 'j.budget_id')
            ->whereNull('b.deleted_at')->whereNotNull('b.pre_snapshot')->whereRaw('jsonb_array_length(coalesce(j.pre_keys, \'[]\'::jsonb)) > 1')
            ->get(['j.id', 'j.qty', 'j.fob_value', 'j.pre_keys', 'b.pre_snapshot']);
        foreach ($jobs as $j) {
            $heads = array_fill_keys(Heads::MANUAL, null);
            foreach (DB::table('psb_budget_lines')->where('budget_job_id', $j->id)->where('head', '<>', Heads::ACC)->get(['head', 'usd']) as $l) {
                if (array_key_exists($l->head, $heads)) {
                    $heads[$l->head] = (float) $heads[$l->head] + (float) $l->usd;
                }
            }
            $snap = json_decode((string) $j->pre_snapshot, true)['jobs'] ?? [];
            $rows = StyleRows::split(['qty' => (float) $j->qty, 'fob_value' => (float) $j->fob_value, 'heads' => $heads], json_decode((string) $j->pre_keys, true) ?: [], $snap);
            if (count($rows) > 1) {
                DB::table('psb_budget_jobs')->where('id', $j->id)->update(['style_rows' => json_encode($rows)]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('psb_budget_jobs', function (Blueprint $table): void {
            $table->dropColumn('style_rows');
        });
    }
};
