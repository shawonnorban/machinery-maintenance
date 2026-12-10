<?php

declare(strict_types=1);

namespace Tests\Feature\PostBudget;

use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PostBudget\Models\PsbBudgetLine;
use App\Modules\PreBudget\Models\PbBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\PreBudget\PreBudgetFixture;
use Tests\TestCase;

/**
 * Pre vs Post vs Issued (AnnotechERP 41 step 5, user 2026-12-07): a
 * post-budget keeps its pre-budget's figures when made; the report shows each
 * head Pre | Post | Issued by budget, contract, buyer and job, a budget head
 * by head, job by job and item by item, a hand-typed budget without Pre, the
 * Dashboard card, and the same as Excel and PDF.
 */
class PostBudgetCompareTest extends TestCase
{
    use PreBudgetFixture;
    use RefreshDatabase;

    /** An approved pre-budget of one knit requisition (Job 26NCL00001, 2000 pcs, CM $7/dz). */
    private function preBudget(): string
    {
        $id = $this->as()->postJson('/api/v1/pre-budget/requisitions', ['rows' => [['values' => ['job_no' => '26NCL00001'] + $this->knit()]]])->assertCreated()->json('data.rows.0.id');
        $no = $this->as()->postJson('/api/v1/pre-budget/budgets', ['requisition_ids' => [$id]])->assertCreated()->json('data.budget_no');
        $this->as()->putJson("/api/v1/pre-budget/budgets/{$no}/costing", [
            'dollar_rate' => 122, 'complete' => true,
            'fabrics' => [['fabrication' => 'Single Jersey 160 GSM', 'knit_rate' => 25, 'dye_rate' => 150]],
            'styles' => [['style' => '2261582', 'cm_per_dz' => 7]],
        ])->assertOk();
        PbBudget::query()->where('budget_no', $no)->update(['contract_no' => 'NCL/C&A/050/JAN/27', 'status' => PbBudget::APPROVED, 'approved_at' => now()]);

        return $no;
    }

    public function test_pre_post_and_issued_by_head_job_and_view(): void
    {
        $pre = $this->preBudget();
        $d = $this->as()->getJson('/api/v1/post-budget/pre-budgets/'.urlencode($pre))->json('data');
        $j = $d['jobs'][0];
        // The post-budget: CM up by 100 over the pre-budget's, and a style the pre-budget did not have.
        $heads = $j['heads'];
        $heads['CM'] = round($heads['CM'] + 100, 2);
        $post = $this->as()->postJson('/api/v1/post-budget/budgets', ['pre_budget_no' => $pre, 'contract_no' => $d['contract_no'], 'budget_date' => now('Asia/Dhaka')->toDateString(), 'jobs' => [
            ['os_order_id' => $j['os_order_id'], 'job_no' => $j['job_no'], 'style' => $j['style'], 'qty' => $j['qty'], 'fob_value' => $j['fob_value'], 'heads' => $heads],
            ['job_no' => '26NCL00002', 'style' => 'EXTRA', 'qty' => 100, 'fob_value' => 500, 'heads' => ['CM' => 50]],
        ]])->assertCreated()->json('data.budget_no');

        // Its pre-budget's figures are kept with it.
        $snap = PsbBudget::query()->firstOrFail()->pre_snapshot;
        $this->assertSame($pre, $snap['pre_budget_no']);
        $this->assertEqualsWithDelta(1166.67, $snap['jobs']['STYLE:2261582']['heads']['CM'], 0.01);

        // Issued: 300 of the job's CM.
        $cm = PsbBudgetLine::query()->where('head', 'CM')->orderByDesc('usd')->firstOrFail();
        $this->as()->postJson('/api/v1/post-budget/issues', ['contract_no' => $d['contract_no'], 'issue_date' => now('Asia/Dhaka')->toDateString(), 'lines' => [['line_id' => $cm->id, 'usd' => 300]]])->assertCreated();

        // By budget: CM Pre 1166.67 | Post 1316.67 (+100 + the extra style's 50) | Issued 300; Total Cost the same way.
        $r = $this->as()->getJson('/api/v1/post-budget/reports/compare')->assertOk()->json('data');
        $this->assertCount(1, $r['rows']);
        $row = $r['rows'][0];
        $this->assertSame([$post, $pre, true], [$row['budget_no'], $row['pre_budget_no'], $row['has_pre']]);
        $this->assertEqualsWithDelta(1166.67, $row['h']['CM']['pre'], 0.01);
        $this->assertEqualsWithDelta(1316.67, $row['h']['CM']['post'], 0.01);
        $this->assertEqualsWithDelta(300, $row['h']['CM']['issued'], 0.01);
        $this->assertEqualsWithDelta($row['h']['KNIT']['pre'], $row['h']['KNIT']['post'], 0.01); // unchanged
        $this->assertEqualsWithDelta(150, $row['h']['TOTAL']['post'] - $row['h']['TOTAL']['pre'], 0.01);
        $this->assertEqualsWithDelta(7000, $row['value_pre'], 0.01);
        $this->assertEqualsWithDelta(7500, $row['value_post'], 0.01);
        $this->assertEqualsWithDelta(150, $r['total']['h']['TOTAL']['post'] - $r['total']['h']['TOTAL']['pre'], 0.01);

        // By job: the extra style is the post-budget's only.
        $jobs = collect($this->as()->getJson('/api/v1/post-budget/reports/compare?view=job')->json('data.rows'))->keyBy('job_no');
        $this->assertTrue($jobs['26NCL00001']['in_pre']);
        $this->assertFalse($jobs['26NCL00002']['in_pre']);
        $this->assertEqualsWithDelta(50, $jobs['26NCL00002']['h']['CM']['post'], 0.01);
        // By contract and buyer: one row each.
        $this->assertSame(1, $this->as()->getJson('/api/v1/post-budget/reports/compare?view=contract')->json('data.rows.0.budgets'));
        $this->assertSame('C&A', $this->as()->getJson('/api/v1/post-budget/reports/compare?view=buyer')->json('data.rows.0.buyer'));

        // One budget head by head and job by job.
        $one = $this->as()->getJson('/api/v1/post-budget/reports/compare/'.urlencode($post))->assertOk()->json('data');
        $this->assertCount(2, $one['jobs']);
        $this->assertEqualsWithDelta(300, $one['h']['CM']['issued'], 0.01);

        // The Dashboard card.
        $card = $this->as()->getJson('/api/v1/post-budget/dashboard')->assertOk()->json('data.compare');
        $this->assertSame(1, $card['budgets']);
        $this->assertEqualsWithDelta(150, $card['post'] - $card['pre'], 0.01);
    }

    public function test_a_hand_typed_budget_has_no_pre_and_the_report_exports(): void
    {
        $buyer = \App\Modules\Merchandise\Models\Buyer::query()->value('id');
        $this->as()->postJson('/api/v1/post-budget/budgets', ['contract_no' => 'MANUAL/01', 'buyer_id' => $buyer, 'budget_date' => now('Asia/Dhaka')->toDateString(),
            'jobs' => [['job_no' => 'M-1', 'qty' => 10, 'fob_value' => 100, 'heads' => ['YARN' => 40, 'CM' => 10]]]])->assertCreated();

        $all = $this->as()->getJson('/api/v1/post-budget/reports/compare')->json('data');
        $row = $all['rows'][0];
        $this->assertFalse($row['has_pre']);
        // The total's Post − Pre counts only budgets with a pre-budget: none here.
        $this->assertFalse($all['total']['has_pre']);
        $this->assertEquals(0, $all['total']['base']['TOTAL']['post']);
        $this->assertEquals(0, $row['h']['TOTAL']['pre']);
        $this->assertEqualsWithDelta(50, $row['h']['TOTAL']['post'], 0.01);
        $this->assertCount(0, $this->as()->getJson('/api/v1/post-budget/reports/compare?pre=with')->json('data.rows'));
        $this->assertCount(1, $this->as()->getJson('/api/v1/post-budget/reports/compare?pre=without')->json('data.rows'));

        $this->as()->get('/api/v1/post-budget/reports/compare/excel?head=ALL')->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $pdf = $this->as()->get('/api/v1/post-budget/reports/compare/pdf?view=job')->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }
}
