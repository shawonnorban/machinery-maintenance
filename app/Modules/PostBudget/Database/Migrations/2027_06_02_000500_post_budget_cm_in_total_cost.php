<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * CM in the Total Cost (user, 2026-12-07): the head "CM ETC." is now "CM",
 * and the Total Cost adds it in ("CM যোগ হয়ে Total Cost দেখাবে"). Every
 * company's Statement Column Setup follows: CM / CM % renamed (when still the
 * old names) and put just before Total Cost / Total Cost %, Total Cost's
 * formula takes CM, and MATCHED, the gap and the balance stop adding CM
 * apart. A formula the company changed itself is left alone. Then each
 * Statement row is worked out again.
 */
return new class extends Migration
{
    private const LABELS = ['cm' => ['CM ETC.', 'CM'], 'cm_pct' => ['CM ETC. %', 'CM %']];

    private const FORMULAS = [
        'total_cost' => ['N({yarn}) + N({knitting}) + N({dyeing}) + N({woven}) + N({aop}) + N({accessories}) + N({embellishment})', 'N({yarn}) + N({knitting}) + N({dyeing}) + N({woven}) + N({aop}) + N({accessories}) + N({embellishment}) + N({cm})'],
        'matched' => ['(N({total_cost}) + N({cm})) / N({value}) * 100', 'N({total_cost}) / N({value}) * 100'],
        'gap' => ['ROUND(N({value}) - N({total_cost}) - N({cm}), 2)', 'ROUND(N({value}) - N({total_cost}), 2)'],
        'balance' => ['N({total_cost}) + N({cm}) - N({issued})', 'N({total_cost}) - N({issued})'],
    ];

    public function up(): void
    {
        $this->apply(false);
        if (DB::table('psb_budgets')->exists()) {
            Artisan::call('postbudget:refresh-statement');
        }
    }

    public function down(): void
    {
        $this->apply(true);
        if (DB::table('psb_budgets')->exists()) {
            Artisan::call('postbudget:refresh-statement');
        }
    }

    private function apply(bool $back): void
    {
        [$from, $to] = $back ? [1, 0] : [0, 1];
        foreach (self::LABELS as $key => $names) {
            // Not where the company already has a column of the new name (labels are unique per company).
            DB::table('psb_columns as c')->where('c.key', $key)->where('c.label', $names[$from])
                ->whereNotExists(fn ($q) => $q->from('psb_columns as o')->whereColumn('o.company_id', 'c.company_id')->where('o.label', $names[$to]))
                ->update(['label' => $names[$to], 'updated_at' => now()]);
        }
        foreach (self::FORMULAS as $key => $formulas) {
            DB::table('psb_columns')->where('key', $key)->where('formula', $formulas[$from])->update(['formula' => $formulas[$to], 'updated_at' => now()]);
        }
        // CM just before Total Cost (and back after it), where the company has them in one group side by side.
        foreach ([['cm', 'total_cost'], ['cm_pct', 'total_cost_pct']] as [$cm, $total]) {
            $rows = DB::table('psb_columns')->whereIn('key', [$cm, $total])->get(['id', 'company_id', 'group_id', 'key', 'sort_order'])->groupBy('company_id');
            foreach ($rows as $pair) {
                $a = $pair->firstWhere('key', $cm);
                $b = $pair->firstWhere('key', $total);
                if (! $a || ! $b || $a->group_id !== $b->group_id || ($back ? $a->sort_order < $b->sort_order : $a->sort_order > $b->sort_order) === false) {
                    continue;
                }
                DB::table('psb_columns')->where('id', $a->id)->update(['sort_order' => $b->sort_order]);
                DB::table('psb_columns')->where('id', $b->id)->update(['sort_order' => $a->sort_order]);
            }
        }
    }
};
