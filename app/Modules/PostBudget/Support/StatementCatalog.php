<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Support;

use App\Modules\PostBudget\Models\PsbColumn;
use App\Modules\PostBudget\Models\PsbGroup;
use App\Shared\Formula\Formula;
use App\Shared\Support\ColumnSetupSnapshot;
use Illuminate\Support\Facades\DB;

/**
 * Post-Budget → Statement's starting sheet (AnnotechERP 41, step 4): Norban's
 * "Statement of Budget Sheet" in its order and names, after which Column
 * Setup is the company's own. Three kinds of column:
 *  - worked out from the budget (COMPUTED): its number, contract, buyer,
 *    jobs, quantity, value, each head's USD and what is issued — read only;
 *  - formulas: each head's % of the Value, FFABRIC, TOTAL COST, MATCHED (the
 *    Total Cost, CM in it, against the Value, red when not 100%), the gap, and
 *    the balances — changeable in Column Setup;
 *  - typed on the sheet: the Excel's Yarn KGS, Yarn / Fabric / Embellishment
 *    purchase and Remarks.
 */
final class StatementCatalog
{
    public const TYPES = ['text', 'longtext', 'number', 'money', 'percent', 'days', 'date', 'dropdown', 'multi', 'system'];

    public const SOURCES = [];

    public const TONES = ['green', 'yellow', 'lightred', 'red', 'brightgreen', 'highlight', 'peach', 'blue', 'orange', 'pink', 'purple', 'gray', 'cyan'];

    public const TEXT_TONES = ['orange', 'green', 'navy', 'red'];

    public const RULE_OPS = ['any', 'blank', 'eq', 'neq', 'contains', 'lt', 'lte', 'gt', 'gte', 'between'];

    /** Worked out from the budget's jobs, lines and issues (StatementSheet::figures); never typed, never a formula. */
    public const COMPUTED = [
        'budget_no', 'status', 'contract_no', 'buyer', 'budget_date', 'job_no', 'qty', 'value',
        'yarn', 'knitting', 'dyeing', 'woven', 'aop', 'accessories', 'embellishment', 'cm', 'acc_issued', 'issued', 'over_lines',
    ];

    public const GROUPS = [
        ['code' => '01', 'name' => '01. Budget', 'tone' => 'green'],
        ['code' => '02', 'name' => '02. Quantity & Value', 'tone' => 'yellow'],
        ['code' => '03', 'name' => '03. Cost (USD)', 'tone' => 'peach'],
        ['code' => '04', 'name' => '04. % of Cost', 'tone' => 'blue'],
        ['code' => '05', 'name' => '05. Issue', 'tone' => 'cyan'],
    ];

    /** @return list<array<string, mixed>> */
    public static function columns(): array
    {
        $usd = ['type' => 'money', 'prefix' => '$', 'decimals' => 2, 'kpi' => 'SUM', 'width' => 110];
        $pct = fn (string $of) => ['type' => 'percent', 'suffix' => '%', 'decimals' => 2, 'width' => 80, 'formula' => "N([{$of}]) / N([Value ($)]) * 100"];
        $red = [['op' => 'lt', 'value' => '0', 'tone' => 'lightred']];

        return [
            ['code' => '01', 'key' => 'serial_no', 'label' => 'SL', 'type' => 'system', 'width' => 50],
            ['code' => '01', 'key' => 'budget_no', 'label' => 'Budget No', 'type' => 'text', 'width' => 150, 'bold' => true],
            ['code' => '01', 'key' => 'contract_no', 'label' => 'Contract No.', 'type' => 'text', 'width' => 160, 'bold' => true],
            ['code' => '01', 'key' => 'buyer', 'label' => 'Buyer', 'type' => 'text', 'width' => 110],
            ['code' => '01', 'key' => 'budget_date', 'label' => 'Date', 'type' => 'date', 'width' => 95],
            ['code' => '01', 'key' => 'status', 'label' => 'Status', 'type' => 'text', 'width' => 80, 'rules' => [['op' => 'eq', 'value' => 'Open', 'tone' => 'green'], ['op' => 'eq', 'value' => 'Legacy', 'tone' => 'gray']]],
            ['code' => '01', 'key' => 'job_no', 'label' => 'Job No', 'type' => 'multi', 'width' => 160],
            ['code' => '01', 'key' => 'remarks', 'label' => 'Remarks', 'type' => 'longtext', 'width' => 180],
            ['code' => '02', 'key' => 'qty', 'label' => 'Qty (pcs)', 'type' => 'number', 'decimals' => 0, 'suffix' => 'Pcs', 'kpi' => 'SUM', 'width' => 100],
            ['code' => '02', 'key' => 'value', 'label' => 'Value ($)', ...$usd, 'width' => 120, 'bold' => true],
            ['code' => '02', 'key' => 'yarn_kgs', 'label' => 'Yarn (kg)', 'type' => 'number', 'decimals' => 0, 'suffix' => 'Kg', 'kpi' => 'SUM', 'width' => 95],
            ['code' => '02', 'key' => 'yarn_purchase', 'label' => 'Yarn Purchase ($)', ...$usd],
            ['code' => '02', 'key' => 'fabric_purchase', 'label' => 'Woven Purchase ($)', ...$usd],
            ['code' => '02', 'key' => 'emb_purchase', 'label' => 'Embellishment Purchase ($)', ...$usd],
            ['code' => '03', 'key' => 'yarn', 'label' => 'Yarn', ...$usd],
            ['code' => '03', 'key' => 'knitting', 'label' => 'Knitting', ...$usd],
            ['code' => '03', 'key' => 'dyeing', 'label' => 'Dyeing', ...$usd],
            ['code' => '03', 'key' => 'woven', 'label' => 'Fabric & Fright', ...$usd],
            ['code' => '03', 'key' => 'aop', 'label' => 'AOP', ...$usd],
            ['code' => '03', 'key' => 'accessories', 'label' => 'Accessories', ...$usd],
            ['code' => '03', 'key' => 'embellishment', 'label' => 'Embellishment', ...$usd],
            // CM, then the Total Cost with CM in it (user, 2026-12-07).
            ['code' => '03', 'key' => 'cm', 'label' => 'CM', ...$usd],
            ['code' => '03', 'key' => 'total_cost', 'label' => 'Total Cost', ...$usd, 'bold' => true,
                'formula' => 'N([Yarn]) + N([Knitting]) + N([Dyeing]) + N([Fabric & Fright]) + N([AOP]) + N([Accessories]) + N([Embellishment]) + N([CM])'],
            ['code' => '04', 'key' => 'yarn_pct', 'label' => 'Yarn %', ...$pct('Yarn')],
            ['code' => '04', 'key' => 'knitting_pct', 'label' => 'Knitting %', ...$pct('Knitting')],
            ['code' => '04', 'key' => 'dyeing_pct', 'label' => 'Dyeing %', ...$pct('Dyeing')],
            ['code' => '04', 'key' => 'woven_pct', 'label' => 'W.Fabric %', ...$pct('Fabric & Fright')],
            ['code' => '04', 'key' => 'fabric_pct', 'label' => 'FFABRIC %', 'type' => 'percent', 'suffix' => '%', 'decimals' => 2, 'width' => 85,
                'formula' => '(N([Yarn]) + N([Knitting]) + N([Dyeing]) + N([Fabric & Fright])) / N([Value ($)]) * 100'],
            ['code' => '04', 'key' => 'aop_pct', 'label' => 'AOP %', ...$pct('AOP')],
            ['code' => '04', 'key' => 'accessories_pct', 'label' => 'Access. %', ...$pct('Accessories')],
            ['code' => '04', 'key' => 'embellishment_pct', 'label' => 'Emblish %', ...$pct('Embellishment')],
            ['code' => '04', 'key' => 'cm_pct', 'label' => 'CM %', ...$pct('CM')],
            ['code' => '04', 'key' => 'total_cost_pct', 'label' => 'Total Cost %', ...$pct('Total Cost'), 'bold' => true],
            // MATCHED (user, 2026-12-06): the Total Cost (every head, CM in it) against the Value — red when the Value is not fully shared out.
            ['code' => '04', 'key' => 'matched', 'label' => 'MATCHED', 'type' => 'percent', 'suffix' => '%', 'decimals' => 2, 'width' => 90, 'bold' => true,
                'formula' => 'N([Total Cost]) / N([Value ($)]) * 100',
                'rules' => [['op' => 'between', 'value' => '99.99', 'value2' => '100.01', 'tone' => 'green'], ['op' => 'lt', 'value' => '99.99', 'tone' => 'lightred'], ['op' => 'gt', 'value' => '100.01', 'tone' => 'lightred']]],
            ['code' => '04', 'key' => 'gap', 'label' => 'Not Shared Out ($)', ...$usd,
                'formula' => 'ROUND(N([Value ($)]) - N([Total Cost]), 2)',
                'rules' => [['op' => 'lt', 'value' => '-1', 'tone' => 'lightred'], ['op' => 'gt', 'value' => '1', 'tone' => 'lightred']]],
            ['code' => '05', 'key' => 'acc_issued', 'label' => 'Accessories Issued ($)', ...$usd],
            ['code' => '05', 'key' => 'acc_balance', 'label' => 'Accessories Balance ($)', ...$usd, 'formula' => 'N([Accessories]) - N([Accessories Issued ($)])', 'rules' => $red],
            ['code' => '05', 'key' => 'issued', 'label' => 'Issued ($)', ...$usd],
            ['code' => '05', 'key' => 'balance', 'label' => 'Balance ($)', ...$usd, 'bold' => true, 'formula' => 'N([Total Cost]) - N([Issued ($)])', 'rules' => $red],
            ['code' => '05', 'key' => 'over_lines', 'label' => 'Lines Over Budget', 'type' => 'number', 'decimals' => 0, 'width' => 85, 'kpi' => 'SUM',
                'rules' => [['op' => 'gt', 'value' => '0', 'tone' => 'lightred']]],
        ];
    }

    public static function snapshotPath(): string
    {
        return dirname(__DIR__).'/Database/Data/statement_column_setup.json';
    }

    /** The company's Statement sheet, made from the saved setup (else this catalog) if it has none yet. */
    public static function ensure(string $companyId): void
    {
        if (PsbColumn::query()->where('company_id', $companyId)->exists()) {
            return;
        }
        DB::transaction(function () use ($companyId): void {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->value('id');
            if (PsbColumn::query()->where('company_id', $companyId)->exists()) {
                return;
            }
            if ($saved = ColumnSetupSnapshot::read(self::snapshotPath())) {
                ColumnSetupSnapshot::restore($companyId, $saved, PsbGroup::class, PsbColumn::class);

                return;
            }
            $groups = [];
            foreach (self::GROUPS as $i => $g) {
                $groups[$g['code']] = PsbGroup::query()->create(['company_id' => $companyId, 'code' => $g['code'], 'name' => $g['name'], 'tone' => $g['tone'] ?? null, 'sort_order' => ($i + 1) * 10, 'is_system' => true, 'active' => true])->id;
            }
            $columns = self::columns();
            $byLabel = array_column($columns, 'key', 'label');
            foreach ($columns as $i => $c) {
                PsbColumn::query()->create([
                    'company_id' => $companyId, 'group_id' => $groups[$c['code']], 'key' => $c['key'], 'label' => $c['label'], 'sort_order' => ($i + 1) * 10,
                    'type' => $c['type'], 'source' => $c['source'] ?? null, 'multiple' => $c['type'] === 'multi', 'prefix' => $c['prefix'] ?? null, 'suffix' => $c['suffix'] ?? null,
                    'decimals' => $c['decimals'] ?? null, 'width' => $c['width'] ?? 130, 'vertical' => false, 'frozen' => $c['key'] === 'contract_no', 'required' => false,
                    'formula' => isset($c['formula']) ? Formula::stored($c['formula'], fn (string $label) => $byLabel[$label] ?? null) : null,
                    'color_rules' => $c['rules'] ?? null, 'text_tone' => null, 'bold' => $c['bold'] ?? false, 'kpi' => $c['kpi'] ?? null, 'is_system' => true,
                ]);
            }
        });
    }
}
