<?php

declare(strict_types=1);

namespace Tests\Feature\PreBudget;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Approval\Models\ApprovalRuleUser;
use App\Modules\Identity\Models\User;
use App\Modules\PreBudget\Support\BudgetApproval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TenantFixture;
use Tests\TestCase;

/**
 * Pre-Budget step 6 (AnnotechERP 33/34): Finalize once the checklist is
 * complete; the Approval Center chain Merchandising Head → CFO → MD (made
 * for the company, each step needing someone to sign); waiting and approved
 * budgets locked with their requisitions; a rejection sends the budget back;
 * withdrawing makes it a draft; Revise copies an approved budget as -R1.
 */
class BudgetApprovalTest extends TestCase
{
    use PreBudgetFixture;
    use RefreshDatabase;

    /** @var array<string, User> */
    private array $signers = [];

    /** @return array{0: string, 1: string} a budget of one knit requisition, its checklist complete, and the requisition's id */
    private function readyBudget(): array
    {
        $id = $this->as()->postJson('/api/v1/pre-budget/requisitions', ['rows' => [['values' => $this->knit()]]])->assertCreated()->json('data.rows.0.id');
        $no = $this->as()->postJson('/api/v1/pre-budget/budgets', ['requisition_ids' => [$id]])->assertCreated()->json('data.budget_no');
        $this->as()->putJson("/api/v1/pre-budget/budgets/{$no}/costing", [
            'dollar_rate' => 122, 'complete' => true,
            'fabrics' => [['fabrication' => 'Single Jersey 160 GSM', 'knit_rate' => 25, 'dye_rate' => 150]],
            'styles' => [['style' => '2261582', 'cm_per_dz' => 7]],
        ])->assertOk();
        $yarn = $this->as()->getJson("/api/v1/pre-budget/budgets/{$no}")->json('data.sections.YARN.lines.0.key');
        $this->as()->putJson("/api/v1/pre-budget/budgets/{$no}/stock", ['complete' => true, 'lines' => [['section' => 'YARN', 'key' => $yarn, 'no_stock' => true, 'lots' => []]]])->assertOk();
        DB::table('pb_accessory_items')->insert(['id' => strtolower((string) Str::ulid()), 'company_id' => $this->delta->id, 'code' => 'ACC-1', 'name' => 'Care Label', 'uom' => 'PCS', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->as()->postJson("/api/v1/pre-budget/budgets/{$no}/boms", ['final' => true, 'styles' => [['style' => '2261582', 'lines' => [
            ['item' => 'Care Label', 'supplier' => 'Huatai Textile', 'nominated' => 'Nominated', 'rate' => 0.03, 'unit' => 'PCS', 'body_cons' => 1, 'extra_percent' => 2],
        ]]]])->assertCreated();

        return [$no, $id];
    }

    /** The chain's three steps, each given its person (Approval Workflow → Action Assignment). */
    private function assignSigners(): void
    {
        $w = BudgetApproval::workflow($this->delta->id);
        foreach (BudgetApproval::steps($w) as $i => $rule) {
            $u = TenantFixture::user($this->delta, 'FACTORY_MANAGER', "signer{$i}@delta.test");
            ApprovalRuleUser::query()->create(['company_id' => $this->delta->id, 'rule_id' => $rule->id, 'user_id' => $u->id]);
            $this->signers[$rule->name] = $u;
        }
    }

    private function asUser(User $u): static
    {
        $this->flushHeaders();

        return $this->withToken(app(IssueApiToken::class)->forUser($u, $this->delta->id, 'Test token')['plain']);
    }

    public function test_finalize_goes_merchandising_head_cfo_md_and_locks_the_budget(): void
    {
        $id = $this->as()->postJson('/api/v1/pre-budget/requisitions', ['rows' => [['values' => $this->knit()]]])->json('data.rows.0.id');
        $draft = $this->as()->postJson('/api/v1/pre-budget/budgets', ['requisition_ids' => [$id]])->json('data.budget_no');
        // The checklist first.
        $this->as()->postJson("/api/v1/pre-budget/budgets/{$draft}/finalize")->assertUnprocessable()->assertJsonValidationErrors('budget');

        [$no, $req] = $this->readyBudget();
        // The chain is made (Merchandising Head → CFO → MD), but nobody signs its steps yet.
        $this->as()->postJson("/api/v1/pre-budget/budgets/{$no}/finalize")->assertUnprocessable()->assertJsonValidationErrors('budget');
        $this->assertSame(BudgetApproval::STEPS, BudgetApproval::steps(BudgetApproval::workflow($this->delta->id))->pluck('name')->all());
        $this->assignSigners();

        $b = $this->as()->postJson("/api/v1/pre-budget/budgets/{$no}/finalize")->assertOk()->json('data');
        $this->assertSame('PENDING', $b['status']);
        $this->assertFalse($b['editable']);
        $this->assertSame('Merchandising Head', $b['approval']['current']);
        $this->assertSame(['CURRENT', 'WAITING', 'WAITING'], array_column($b['approval']['levels'], 'state'));

        // Waiting: the budget, its BOM and its requisition are locked.
        $this->as()->patchJson("/api/v1/pre-budget/budgets/{$no}", ['version' => $b['version'], 'contract_no' => 'X'])->assertUnprocessable();
        $this->as()->patchJson('/api/v1/pre-budget/requisitions', ['rows' => [['id' => $req, 'version' => 1, 'values' => ['order_color' => 'Red']]]])
            ->assertUnprocessable()->assertJsonValidationErrors('rows.0.id');

        // In the Approval Center inbox of the first signer only; the sender cannot sign it.
        $this->as()->postJson("/api/v1/pre-budget/budgets/{$no}/decision", ['action' => 'approve'])->assertForbidden();
        $this->asUser($this->signers['CFO'])->postJson("/api/v1/pre-budget/budgets/{$no}/decision", ['action' => 'approve'])->assertForbidden();
        foreach (BudgetApproval::STEPS as $step) {
            $b = $this->asUser($this->signers[$step])->postJson("/api/v1/pre-budget/budgets/{$no}/decision", ['action' => 'approve', 'comment' => "OK {$step}"])->assertOk()->json('data');
        }
        $this->assertSame('APPROVED', $b['status']);
        $this->assertSame(['APPROVED', 'APPROVED', 'APPROVED'], array_column($b['approval']['levels'], 'state'));
        $this->assertSame($this->signers['MD']->name, $b['approval']['approved_by']);

        $list = collect($this->as()->getJson('/api/v1/pre-budget/budgets/finalized')->assertOk()->json('data'))->firstWhere('budget_no', $no);
        $this->assertSame('APPROVED', $list['status']);

        // The approval opens by the budget's number (2026-12-08, no id in a URL), with the budget's own figures,
        // each step's signer and comment, the history by name, and the budget's link keeping its ?budget=.
        $ap = $this->as()->getJson('/api/v1/approval-requests/'.urlencode($no))->assertOk()->json('data');
        $this->assertSame($no, $ap['ref_no']);
        $this->assertSame("/pre-budget/budget-finalized?budget={$no}", $ap['entity']['url']);
        $this->assertSame(['APPROVED', 'APPROVED', 'APPROVED'], array_column($ap['steps'], 'state'));
        $this->assertSame([$this->signers['Merchandising Head']->name, 'OK Merchandising Head'], [$ap['steps'][0]['by'], $ap['steps'][0]['comment']]);
        $this->assertContains($this->signers['CFO']->name, $ap['steps'][1]['approvers']);
        $this->assertContains($this->signers['MD']->name, array_column($ap['actions'], 'by'));
        $this->assertNotEmpty($ap['details']['facts']);
        $this->assertGreaterThan(0, collect($ap['details']['figures']['rows'])->firstWhere('bold', true)['usd']);
        $this->assertCount(1, $ap['details']['table']['rows']);
        $this->assertSame("/pre-budget/budget-finalized?budget={$no}", $ap['details']['links'][0]['url']);

        // Revise: -R1 a draft with the same requisitions, costing, stock and BOM; the approved one kept as REVISED.
        $r1 = $this->as()->postJson("/api/v1/pre-budget/budgets/{$no}/revise")->assertCreated()->json('data.budget_no');
        $this->assertSame("{$no}-R1", $r1);
        $rev = $this->as()->getJson("/api/v1/pre-budget/budgets/{$r1}")->assertOk()->json('data');
        $this->assertSame('DRAFT', $rev['status']);
        $this->assertTrue($rev['check']['costing'] && $rev['check']['stock'] && $rev['check']['bom']);
        $this->assertEquals($b['costs']['accessories'], $rev['costs']['accessories']);
        $this->assertSame('REVISED', $this->as()->getJson("/api/v1/pre-budget/budgets/{$no}")->json('data.status'));
        // The requisition opens again with the revision.
        $this->as()->patchJson('/api/v1/pre-budget/requisitions', ['rows' => [['id' => $req, 'version' => 1, 'values' => ['order_color' => 'Red']]]])->assertOk();
    }

    /**
     * The Budget Report (user, 2026-11-29): Approved budgets only unless
     * asked; the sheet's costs added up again from the style rows; a revised
     * budget leaves at once.
     */
    public function test_the_budget_report_counts_approved_budgets_and_adds_up_to_the_sheet(): void
    {
        [$no] = $this->readyBudget();
        $this->assignSigners();
        $report = fn (array $q = []) => $this->as()->getJson('/api/v1/pre-budget/reports/budget?'.http_build_query($q))->assertOk()->json('data');

        // A draft is not counted unless Draft is asked for.
        $this->assertSame(['APPROVED'], $report()['statuses']);
        $this->assertSame(0, $report()['counts']['budgets']);
        $this->assertSame(1, $report(['status' => ['DRAFT']])['counts']['budgets']);

        $this->as()->postJson("/api/v1/pre-budget/budgets/{$no}/finalize")->assertOk();
        foreach (BudgetApproval::STEPS as $step) {
            $b = $this->asUser($this->signers[$step])->postJson("/api/v1/pre-budget/budgets/{$no}/decision", ['action' => 'approve'])->assertOk()->json('data');
        }
        $r = $report();
        $this->assertSame(1, $r['counts']['budgets']);
        $t = $r['totals'];
        $this->assertEqualsWithDelta($b['fob']['gross'], $t['fob_value'], 0.01);
        $this->assertEqualsWithDelta($b['costs']['yarn'], $t['yarn_value'], 0.01);
        $this->assertEqualsWithDelta($b['costs']['knitting'], $t['knitting'], 0.01);
        $this->assertEqualsWithDelta($b['costs']['dyeing'], $t['dyeing'], 0.01);
        $this->assertEqualsWithDelta($b['costs']['accessories'], $t['accessories'], 0.01);
        $this->assertEqualsWithDelta($b['costs']['cm'], $t['cm'], 0.01);
        $this->assertEqualsWithDelta($b['costs']['total'], $t['total_cost'], 0.02);
        // CM, All Utilities and the two together, as the sheet's last lines, with their % of the Net FOB.
        $this->assertEqualsWithDelta($b['costs']['others'], $t['utilities'], 0.02);
        $this->assertEqualsWithDelta(($b['costs']['cm'] + $b['costs']['others']) / $b['fob']['net'] * 100, $t['cm_utilities_pct'], 0.01);
        $this->assertEqualsWithDelta($b['costs']['cm'] / $b['fob']['net'] * 100, $t['cm_pct'], 0.01);
        $this->assertEqualsWithDelta($b['sections']['YARN']['totals']['total_req'], $t['required'], 0.01);
        // Every view adds up to the same; the budget view names it, the factory view its factory.
        foreach (['factory', 'budget', 'style', 'job', 'item'] as $v) {
            $this->assertEqualsWithDelta($t['total_cost'], array_sum(array_column($r['views'][$v], 'total_cost')), 0.02, $v);
        }
        $this->assertSame($no, $r['views']['budget'][0]['budget_no']);
        $this->assertSame('Norban Composite', $r['views']['factory'][0]['factory']);
        $this->assertContains('C&A', $r['options']['buyer']);
        $this->assertSame(0, $report(['buyer' => 'Nobody'])['counts']['budgets']);

        // Excel, by style.
        $this->as()->get('/api/v1/pre-budget/reports/budget/export?view=style')->assertOk();

        // Revised: out at once, back only when approved again.
        $this->as()->postJson("/api/v1/pre-budget/budgets/{$no}/revise")->assertCreated();
        $this->assertSame(0, $report()['counts']['budgets']);
    }

    /**
     * The other reports (user, 2026-11-29): Yarn, Short / Excess Purchase,
     * Accessories, Approval, Monthly Summary and the Audit Log (admins only).
     */
    public function test_the_yarn_purchase_accessories_approval_monthly_and_audit_reports(): void
    {
        [$no] = $this->readyBudget();
        $this->assignSigners();
        $sheet = $this->as()->getJson("/api/v1/pre-budget/budgets/{$no}")->json('data');
        $line = $sheet['sections']['YARN']['lines'][0];
        // Bought 100 kg short, and the shortage bought later at $4.
        $this->as()->patchJson("/api/v1/pre-budget/budgets/{$no}", ['version' => $sheet['version'], 'lines' => [
            ['section' => 'YARN', 'key' => $line['key'], 'pi_qty' => $line['total_req'] - 100, 'price' => 4, 'shortage_action' => 'PURCHASE'],
        ]])->assertOk();
        $this->as()->postJson("/api/v1/pre-budget/budgets/{$no}/finalize")->assertOk();
        foreach (BudgetApproval::STEPS as $step) {
            $b = $this->asUser($this->signers[$step])->postJson("/api/v1/pre-budget/budgets/{$no}/decision", ['action' => 'approve'])->assertOk()->json('data');
        }
        $get = fn (string $path) => $this->as()->getJson("/api/v1/pre-budget/reports/{$path}")->assertOk()->json('data');

        // Yarn: the line's figures, by yarn count.
        $y = $get('yarn');
        $this->assertEqualsWithDelta($b['sections']['YARN']['totals']['total_req'], $y['totals']['required'], 0.01);
        $this->assertEqualsWithDelta(-100, round($y['totals']['diff']), 1);
        $this->assertEqualsWithDelta(400, $y['totals']['short_value'], 0.01);
        $this->assertCount(1, $y['views']['yarn_count']);

        // Short Purchase lists the line; Excess Purchase does not.
        $short = $get('purchase/short');
        $this->assertCount(1, $short['rows']);
        $this->assertSame(['PURCHASE', 400.0], [$short['rows'][0]['action'], (float) $short['rows'][0]['value']]);
        $this->assertCount(0, $get('purchase/excess')['rows']);

        // Accessories: the BOM's value, by item and in the style × item table.
        $acc = $get('accessories');
        $this->assertEqualsWithDelta($b['costs']['accessories'], $acc['totals']['value'], 0.01);
        $this->assertSame('Care Label', $acc['views']['item'][0]['item']);
        $this->assertSame(['Care Label'], $acc['matrix']['items']);

        // Approval: one round, each step signed, no returns; each signer approved one.
        $ap = $get('approval');
        $this->assertSame(1, $ap['summary']['approved']);
        $this->assertSame(BudgetApproval::STEPS, $ap['steps']);
        $this->assertSame([$this->signers['Merchandising Head']->name, $this->signers['CFO']->name, $this->signers['MD']->name], array_column($ap['rows'][0]['steps'], 'by'));
        $this->assertSame([1, 1, 1], array_column($ap['approvers'], 'approved'));

        // Monthly Summary: the month it was approved.
        $m = $get('monthly');
        $this->assertSame(1, $m['totals']['budgets']);
        $this->assertEqualsWithDelta($b['fob']['gross'], $m['totals']['fob_value'], 0.01);
        $this->assertSame(1, collect($m['months'])->sum('budgets'));

        // Excel for each.
        foreach (['yarn/export?view=gsm', 'purchase/short/export', 'accessories/export?view=matrix', 'approval/export', 'monthly/export?view=buyer', 'audit/export'] as $x) {
            $this->as()->get("/api/v1/pre-budget/reports/{$x}")->assertOk();
        }

        // The Audit Log: every save, for admins only.
        $audit = $get('audit');
        $this->assertContains('FINALIZE', array_column($audit['rows'], 'kind'));
        $this->assertSame($no, collect($audit['rows'])->firstWhere('kind', 'FINALIZE')['ref']);
        $this->asUser($this->signers['CFO'])->getJson('/api/v1/pre-budget/reports/audit')->assertForbidden();
    }

    /**
     * The merchandising roles (user, 2026-11-29): Merchandiser creates, edits,
     * prints and exports; the Merchandising Head also deletes and approves;
     * neither holds Pre-Budget's setup. A Merchandiser cannot sign a budget.
     */
    public function test_merchandiser_and_head_hold_pre_budget_and_dev_sample_as_agreed(): void
    {
        $merch = TenantFixture::user($this->delta, 'MERCHANDISER', 'merch@delta.test');
        $head = TenantFixture::user($this->delta, 'MERCHANDISING_HEAD', 'head@delta.test');
        $grants = fn (User $u) => collect($this->asUser($u)->getJson('/api/v1/auth/permissions')->assertOk()->json('data.permissions'))
            ->filter(fn ($p) => str_starts_with($p, 'prebudget.') || str_starts_with($p, 'devsample.'))->sort()->values()->all();
        $this->assertEqualsCanonicalizing(['prebudget.view', 'prebudget.create', 'prebudget.update', 'prebudget.print', 'prebudget.export',
            'devsample.view', 'devsample.create', 'devsample.update', 'devsample.report', 'devsample.print', 'devsample.export'], $grants($merch));
        $this->assertEqualsCanonicalizing(['prebudget.view', 'prebudget.view_all', 'prebudget.create', 'prebudget.update', 'prebudget.delete', 'prebudget.approve', 'prebudget.print', 'prebudget.export',
            'devsample.view', 'devsample.view_all', 'devsample.create', 'devsample.update', 'devsample.delete', 'devsample.report', 'devsample.print', 'devsample.export'], $grants($head));

        // A Merchandiser cannot sign, even a budget waiting (refused, or not even shown when it is another team's buyer).
        [$no] = $this->readyBudget();
        $this->assignSigners();
        $this->as()->postJson("/api/v1/pre-budget/budgets/{$no}/finalize")->assertOk();
        $this->assertContains($this->asUser($merch)->postJson("/api/v1/pre-budget/budgets/{$no}/decision", ['action' => 'approve'])->status(), [403, 404]);
    }

    public function test_the_phones_budget_list_shows_every_budget_as_a_card_with_its_counts_and_filters(): void
    {
        $id = $this->as()->postJson('/api/v1/pre-budget/requisitions', ['rows' => [['values' => $this->knit()]]])->json('data.rows.0.id');
        $draft = $this->as()->postJson('/api/v1/pre-budget/budgets', ['requisition_ids' => [$id]])->json('data.budget_no');
        [$no] = $this->readyBudget();
        $this->assignSigners();
        $this->as()->postJson("/api/v1/pre-budget/budgets/{$no}/finalize")->assertOk();

        $cards = $this->as()->getJson('/api/v1/pre-budget/budgets/cards')->assertOk()->json('data');
        // Every state counted, from the database — none made up.
        $this->assertSame(['ALL' => 2, 'MINE' => 0, 'DRAFT' => 1, 'PENDING' => 1, 'APPROVED' => 0, 'RETURNED' => 0, 'REVISED' => 0, 'CANCELLED' => 0], $cards['counts']);
        $this->assertSame(['factories' => ['NCL'], 'departments' => ['Mens'], 'brands' => ['Clockhouse'], 'buyers' => ['C&A']], array_intersect_key($cards['options'], array_flip(['factories', 'departments', 'brands', 'buyers'])));
        $this->assertSame(['current' => 1, 'last' => 1, 'per_page' => 20, 'total' => 2], $cards['page']);
        $sent = collect($cards['rows'])->firstWhere('budget_no', $no);
        $this->assertSame(['C&A', ['Clockhouse'], 1, 1, $this->owner->name, 'Merchandising Head'], [$sent['buyer'], $sent['brands'], $sent['styles'], $sent['items'], $sent['created_by'], $sent['waiting_at']['current']]);
        // The budget's own figures (the card's foot): the order, Net FOB, cost and the margin between them; the date of its state.
        $this->assertSame(2000, (int) $sent['order_qty']);
        $this->assertEqualsWithDelta($sent['net_fob'] - $sent['total_cost'], $sent['margin'], 0.01);
        $this->assertSame('submitted', $sent['event']);
        // What may be done here follows the budget's own rules: a sent one withdrawn, not finalized; a draft finalized once its checklist is done, or deleted.
        $this->assertSame(['finalize' => false, 'withdraw' => true, 'revise' => false, 'delete' => false], $sent['actions']);
        $this->assertNull($sent['check']);
        $open = collect($cards['rows'])->firstWhere('budget_no', $draft);
        $this->assertSame([true, ['costing' => false, 'stock' => false, 'bom' => false]], [$open['actions']['finalize'], $open['check']]);

        // A state, a search (brand, style, job no …), a fiscal year (July–June), a factory, department, buyer and brand — all together; the counts follow every filter but the state.
        $nos = fn (string $query) => array_column($this->as()->getJson("/api/v1/pre-budget/budgets/cards?{$query}")->json('data.rows'), 'budget_no');
        $this->assertSame([$draft], $nos('status=DRAFT'));
        $this->assertSame([$no], $nos('status=PENDING&q='.urlencode('clockhouse')));
        $this->assertCount(2, $nos('q=2261582'));
        $this->assertSame([$no], $nos('q='.urlencode($no)));
        $start = now('Asia/Dhaka')->month >= 7 ? now('Asia/Dhaka')->year : now('Asia/Dhaka')->year - 1;
        $this->assertCount(2, $nos('fy='.sprintf('%d-%02d', $start, ($start + 1) % 100).'&dept=Mens&factory=NCL&buyer='.urlencode('C&A').'&brand=Clockhouse'));
        $this->assertSame([], $nos('dept=Ladies'));
        $this->assertSame([], $nos('fy='.sprintf('%d-%02d', $start - 1, $start % 100)));
        $this->assertSame(0, $this->as()->getJson('/api/v1/pre-budget/budgets/cards?brand=Nobody')->json('data.counts.ALL'));
        $this->as()->getJson('/api/v1/pre-budget/budgets/cards?fy=2026')->assertUnprocessable();
        // A page at a time, the size one of 10, 20, 50.
        $this->assertSame(['current' => 1, 'last' => 1, 'per_page' => 10, 'total' => 2], $this->as()->getJson('/api/v1/pre-budget/budgets/cards?per_page=10')->json('data.page'));
        $this->assertSame([], $this->as()->getJson('/api/v1/pre-budget/budgets/cards?per_page=10&page=2')->json('data.rows'));
        $this->as()->getJson('/api/v1/pre-budget/budgets/cards?per_page=500')->assertUnprocessable();

        // The first signer sees it waiting at their step (MINE), and only the sent one; the detail carries each requisition's brand.
        $signer = $this->asUser($this->signers['Merchandising Head'])->getJson('/api/v1/pre-budget/budgets/cards?status=MINE')->json('data');
        $this->assertSame([$no], array_column($signer['rows'], 'budget_no'));
        $this->assertTrue($signer['rows'][0]['can_act']);
        $this->assertSame('Clockhouse', $this->as()->getJson("/api/v1/pre-budget/budgets/{$no}")->json('data.requisitions.0.brand'));
    }

    public function test_a_rejection_sends_the_budget_back_and_withdrawing_makes_it_a_draft(): void
    {
        [$no] = $this->readyBudget();
        $this->assignSigners();
        $this->as()->postJson("/api/v1/pre-budget/budgets/{$no}/finalize")->assertOk();
        $this->asUser($this->signers['Merchandising Head'])->postJson("/api/v1/pre-budget/budgets/{$no}/decision", ['action' => 'approve'])->assertOk();
        // A rejection needs a reason; with one, the budget is back with the merchandiser.
        $this->asUser($this->signers['CFO'])->postJson("/api/v1/pre-budget/budgets/{$no}/decision", ['action' => 'reject'])->assertUnprocessable();
        $b = $this->asUser($this->signers['CFO'])->postJson("/api/v1/pre-budget/budgets/{$no}/decision", ['action' => 'reject', 'comment' => 'CM too low'])->assertOk()->json('data');
        $this->assertSame('RETURNED', $b['status']);
        $this->assertSame('CM too low', collect($b['approval']['history'])->firstWhere('action', 'REJECTED')['comment']);

        // Sent again, then taken back by the sender: a draft.
        $b = $this->as()->postJson("/api/v1/pre-budget/budgets/{$no}/finalize")->assertOk()->json('data');
        $this->assertSame('PENDING', $b['status']);
        $this->assertTrue($b['can_withdraw']);
        $b = $this->as()->postJson("/api/v1/pre-budget/budgets/{$no}/withdraw")->assertOk()->json('data');
        $this->assertSame('DRAFT', $b['status']);
        $this->assertTrue($b['editable']);
    }
}
