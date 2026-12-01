<?php

declare(strict_types=1);

use App\Modules\OrderSummary\Support\Sheet;
use App\Modules\PreBudget\Support\MerchLists;
use App\Shared\Formula\Formula;
use App\Shared\Formula\FormulaSet;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Order Summary's fabric columns as the requisition names them (user,
 * 2026-12-01), so a picked order brings its fabric along:
 *
 *  - Composition → "Fabric Composition", Fabric Details → "Fabrication"
 *    (only where a company still has the old name — one it renamed itself stays);
 *  - Fabrication worked out in the requisition's order: Fabric Type + Fabric
 *    Composition + GSM (where it was those three in another order);
 *  - GSM picks from Pre-Budget's GSM list, as Fabric Type and Composition
 *    already do: each order's GSM becomes the list's spelling (160 → 160 GSM,
 *    330-340 → 330-340 GSM), a value the list lacks is added to it;
 *  - every order's Fabrication worked out again (stored, for the list's
 *    filters and Excel) — quietly, not logged as edits.
 */
return new class extends Migration
{
    private const FORMULA = 'JOIN(" ", {fabric_type}, {composition}, {gsm})';

    public function up(): void
    {
        foreach (DB::table('os_columns')->distinct()->pluck('company_id') as $company) {
            $cols = DB::table('os_columns')->where('company_id', $company);
            (clone $cols)->where('key', 'composition')->where('label', 'Composition')->update(['label' => 'Fabric Composition', 'updated_at' => now()]);
            (clone $cols)->where('key', 'fabric_details')->where('label', 'Fabric Details')->update(['label' => 'Fabrication', 'updated_at' => now()]);
            $details = (clone $cols)->where('key', 'fabric_details')->first(['id', 'formula']);
            if ($details && $details->formula !== self::FORMULA && collect(['{fabric_type}', '{composition}', '{gsm}'])->every(fn ($k) => str_contains((string) $details->formula, $k))
                && substr_count((string) $details->formula, '{') === 3) {
                DB::table('os_columns')->where('id', $details->id)->update(['formula' => self::FORMULA, 'updated_at' => now()]);
            }
            (clone $cols)->where('key', 'gsm')->update(['source' => 'pb:GSM', 'updated_at' => now()]);

            // The sheet's formulas as Sheet builds them, to work Fabrication (and whatever follows it) out again.
            $formulas = new FormulaSet(DB::table('os_columns')->where('company_id', $company)->get(['key', 'formula', 'type', 'decimals', 'pair_reduce'])
                ->mapWithKeys(fn ($c) => [$c->key => ['formula' => $c->formula, 'type' => $c->type, 'decimals' => $c->decimals, 'reduce' => $c->pair_reduce]])->all());
            $today = Sheet::today();
            $spelled = [];
            DB::table('os_orders')->where('company_id', $company)->orderBy('id')->select(['id', 'values'])->chunk(200, function ($rows) use ($company, &$spelled, $formulas, $today): void {
                foreach ($rows as $row) {
                    $old = json_decode((string) $row->values, true) ?: [];
                    $v = $old;
                    $gsm = is_scalar($v['gsm'] ?? null) ? trim((string) $v['gsm']) : '';
                    if ($gsm !== '') {
                        $v['gsm'] = $spelled[$gsm] ??= MerchLists::ensure($company, 'GSM', $gsm);
                    }
                    $next = array_filter($formulas->apply($v, $today), fn ($x) => ! Formula::blank($x));
                    if ($next != $old) {
                        DB::table('os_orders')->where('id', $row->id)->update(['values' => json_encode($next, JSON_UNESCAPED_UNICODE)]);
                    }
                }
            });
        }
    }

    public function down(): void
    {
        // The names, the order and the GSM spellings stay; Column Setup can change any of them.
    }
};
