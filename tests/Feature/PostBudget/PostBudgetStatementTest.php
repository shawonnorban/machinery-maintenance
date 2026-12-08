<?php

declare(strict_types=1);

namespace Tests\Feature\PostBudget;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Merchandise\Models\Buyer;
use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PostBudget\Models\PsbBudgetLine;
use App\Modules\PostBudget\Models\PsbChange;
use App\Modules\Tenancy\Models\Company;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\TenantFixture;
use Tests\TestCase;

/**
 * Post-Budget step 4 (AnnotechERP 41): the Statement — a row per budget with
 * its worked-out figures, the formula columns (each head's %, MATCHED, the
 * gap, the balances), the totals row, a typed column edited in Bulk Edit
 * (worked-out ones read only), the row following an issue, a header filter,
 * Column Setup adding a formula and refusing one on a worked-out column, and
 * the Excel.
 */
class PostBudgetStatementTest extends TestCase
{
    use RefreshDatabase;

    private Company $delta;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->delta = TenantFixture::company('Delta Apparels Ltd', 'DAL');
        TenantFixture::actingAsTenant($this->delta);
        $this->owner = TenantFixture::user($this->delta, 'COMPANY_OWNER', 'owner@delta.test');
        $buyer = Buyer::query()->create(['company_id' => $this->delta->id, 'code' => 'CNA', 'name' => 'C&A Buying', 'short_name' => 'C&A', 'pi_address' => 'EU', 'registered_from' => '2026-01-01', 'active' => true]);
        // A budget fully shared out (1000 of 1000) and one that is not (600 of 1000).
        foreach ([['NCL/C&A/001', 'J1', ['YARN' => 400, 'KNIT' => 50, 'DYE' => 150, 'CM' => 400]], ['NCL/C&A/002', 'J2', ['YARN' => 300, 'CM' => 300]]] as [$contract, $job, $heads]) {
            $this->api()->postJson('/api/v1/post-budget/budgets', ['contract_no' => $contract, 'buyer_id' => $buyer->id, 'budget_date' => '2026-12-01', 'jobs' => [['job_no' => $job, 'qty' => 100, 'fob_value' => 1000, 'heads' => $heads]]])->assertCreated();
        }
    }

    public function test_each_budget_is_a_row_with_its_figures_formulas_and_totals(): void
    {
        $meta = $this->api()->getJson('/api/v1/post-budget/statement/meta')->assertOk()->json('data');
        $cols = collect($meta['columns'])->keyBy('key');
        $this->assertSame('view', $cols['yarn']['access']); // worked out from the budget
        $this->assertTrue($cols['yarn']['computed']);
        $this->assertSame('view', $cols['matched']['access']); // a formula
        $this->assertSame('edit', $cols['yarn_kgs']['access']); // typed on the sheet
        $this->assertSame('CM', $cols['cm']['label']); // not "CM ETC." (user, 2026-12-07)
        $this->assertFalse($meta['can']['create']);

        $data = $this->api()->getJson('/api/v1/post-budget/statement')->assertOk()->json('data');
        [$a, $b] = $data['rows'];
        $this->assertSame('NCL/C&A/001', $a['values']['contract_no']);
        $this->assertSame(['J1'], $a['values']['job_no']);
        $this->assertEqualsWithDelta(1000, $a['values']['total_cost'], 0.001); // 400 + 50 + 150 + CM 400: CM in it
        $this->assertEqualsWithDelta(40, $a['values']['yarn_pct'], 0.001);
        $this->assertEqualsWithDelta(60, $a['values']['fabric_pct'], 0.001); // yarn + knit + dye
        $this->assertEqualsWithDelta(100, $a['values']['matched'], 0.001);
        $this->assertEqualsWithDelta(0, $a['values']['gap'] ?? 0, 0.001);
        $this->assertEqualsWithDelta(60, $b['values']['matched'], 0.001); // not fully shared out
        $this->assertEqualsWithDelta(400, $b['values']['gap'], 0.001);
        $this->assertEqualsWithDelta(2000, $data['totals']['value'], 0.001);
        $this->assertEqualsWithDelta(1600, $data['totals']['total_cost'], 0.001);
    }

    public function test_a_typed_column_is_edited_a_worked_out_one_is_not_and_an_issue_shows(): void
    {
        $row = $this->api()->getJson('/api/v1/post-budget/statement')->json('data.rows.0');
        $res = $this->api()->patchJson('/api/v1/post-budget/statement', ['rows' => [['id' => $row['id'], 'version' => $row['version'], 'values' => ['yarn_kgs' => '1,250', 'remarks' => 'Lot 1', 'yarn' => 99999]]]])
            ->assertOk()->json('data.rows.0');
        $this->assertEquals(1250, $res['values']['yarn_kgs']);
        $this->assertSame('Lot 1', $res['values']['remarks']);
        $this->assertEqualsWithDelta(400, $res['values']['yarn'], 0.001); // worked out: left as the budget says
        $this->assertTrue(PsbChange::query()->where('kind', 'CELL')->where('column_key', 'yarn_kgs')->exists());

        // A stale version comes back as a conflict.
        $this->api()->patchJson('/api/v1/post-budget/statement', ['rows' => [['id' => $row['id'], 'version' => $row['version'], 'values' => ['remarks' => 'x']]]])->assertOk()->assertJsonCount(1, 'data.conflicts');

        // An issue on the yarn line: Issued and Balance follow; the typed cells stay.
        $line = PsbBudgetLine::query()->where('budget_id', $row['id'])->where('head', 'YARN')->value('id');
        $this->api()->postJson('/api/v1/post-budget/issues', ['contract_no' => 'NCL/C&A/001', 'issue_date' => '2026-12-05', 'lines' => [['line_id' => $line, 'usd' => 450]], 'confirm_over' => true])->assertCreated();
        $v = PsbBudget::query()->find($row['id'])->values;
        $this->assertEqualsWithDelta(450, $v['issued'], 0.001);
        $this->assertEqualsWithDelta(550, $v['balance'], 0.001); // Total Cost 1000 (CM in it) − 450
        $this->assertSame(1, $v['over_lines']); // yarn 450 against 400
        $this->assertEquals(1250, $v['yarn_kgs']);

        // A header filter on a worked-out column.
        $only = $this->api()->getJson('/api/v1/post-budget/statement?'.http_build_query(['f' => ['contract_no' => ['NCL/C&A/002']]]))->json('data.rows');
        $this->assertSame(['NCL/C&A/002'], array_column(array_column($only, 'values'), 'contract_no'));
    }

    public function test_column_setup_adds_a_formula_and_keeps_worked_out_columns_formula_free(): void
    {
        $setup = $this->api()->getJson('/api/v1/post-budget/columns')->assertOk()->json('data');
        $group = collect($setup['groups'])->firstWhere('code', '04')['id'];
        $this->api()->postJson('/api/v1/post-budget/columns', ['label' => 'Yarn per pc', 'group_id' => $group, 'type' => 'money', 'decimals' => 2, 'formula' => 'N([Yarn]) / N([Qty (pcs)])'])
            ->assertCreated()->assertJsonPath('data.recalculated', 2);
        $this->assertEqualsWithDelta(4, $this->api()->getJson('/api/v1/post-budget/statement')->json('data.rows.0.values.yarn_per_pc'), 0.001);

        $this->api()->patchJson('/api/v1/post-budget/columns/yarn', ['label' => 'Yarn', 'group_id' => collect($setup['groups'])->firstWhere('code', '03')['id'], 'type' => 'money', 'formula' => '1'])
            ->assertUnprocessable()->assertJsonValidationErrors('formula');
    }

    public function test_pending_issue_and_the_dashboard_follow_the_issues(): void
    {
        $yarn = PsbBudgetLine::query()->where('head', 'YARN')->orderBy('usd', 'desc')->first(); // J1: 400
        $this->api()->postJson('/api/v1/post-budget/issues', ['contract_no' => 'NCL/C&A/001', 'issue_date' => '2026-12-05', 'lines' => [['line_id' => $yarn->id, 'usd' => 450]], 'confirm_over' => true])->assertCreated();

        $pending = $this->api()->getJson('/api/v1/post-budget/reports/pending')->assertOk()->json('data');
        $this->assertNotContains($yarn->id, array_column($pending['rows'], 'id')); // fully issued (and over)
        $over = $this->api()->getJson('/api/v1/post-budget/reports/pending?show=over')->json('data.rows');
        $this->assertSame([$yarn->id], array_column($over, 'id'));
        $this->assertEquals(-50, $over[0]['balance']);

        $d = $this->api()->getJson('/api/v1/post-budget/dashboard')->assertOk()->json('data');
        $this->assertSame(2, $d['budgets']);
        $this->assertEquals(2000, $d['value']);
        $this->assertSame(1, $d['not_matched']); // the 600-of-1000 budget
        $this->assertSame(1, $d['over_lines']);
        $this->assertEquals(450, $d['issued']);
        $this->assertSame(['NCL/C&A/002', 'NCL/C&A/001'], array_column($d['top'], 'contract_no')); // most still to issue first: 600, then 1000 − 450
    }

    public function test_the_statement_goes_to_excel(): void
    {
        $res = $this->api()->get('/api/v1/post-budget/statement/export?cols=budget_no,contract_no,value,matched')->assertOk();
        $this->assertStringContainsString('spreadsheetml', (string) $res->headers->get('Content-Type'));
        $this->assertStringContainsString('Statement-of-Budget-', (string) $res->headers->get('Content-Disposition'));
    }

    private function api(): static
    {
        $this->flushHeaders();
        ['plain' => $plain] = app(IssueApiToken::class)->forUser($this->owner, $this->delta->id, 'Test token');

        return $this->withToken($plain);
    }
}
