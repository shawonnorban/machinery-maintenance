<?php

declare(strict_types=1);

namespace Tests\Feature\PostBudget;

use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PreBudget\Models\PbBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\PreBudget\PreBudgetFixture;
use Tests\TestCase;

/**
 * Post-Budget from an approved Pre-Budget (user, 2026-12-07): only approved
 * pre-budgets are offered; one brings its contract, buyer, styles / jobs and
 * head USD; the post-budget may add or drop styles; one post-budget per
 * pre-budget; a budget typed by hand still saves.
 */
class PostBudgetFromPreBudgetTest extends TestCase
{
    use PreBudgetFixture;
    use RefreshDatabase;

    /** A pre-budget of one knit requisition with Job No 26NCL00001, costed. */
    private function preBudget(bool $approve = true): string
    {
        $id = $this->as()->postJson('/api/v1/pre-budget/requisitions', ['rows' => [['values' => ['job_no' => '26NCL00001'] + $this->knit()]]])->assertCreated()->json('data.rows.0.id');
        $no = $this->as()->postJson('/api/v1/pre-budget/budgets', ['requisition_ids' => [$id]])->assertCreated()->json('data.budget_no');
        $this->as()->putJson("/api/v1/pre-budget/budgets/{$no}/costing", [
            'dollar_rate' => 122, 'complete' => true,
            'fabrics' => [['fabrication' => 'Single Jersey 160 GSM', 'knit_rate' => 25, 'dye_rate' => 150]],
            'styles' => [['style' => '2261582', 'cm_per_dz' => 7]],
        ])->assertOk();
        PbBudget::query()->where('budget_no', $no)->update(['contract_no' => 'NCL/C&A/050/JAN/27'] + ($approve ? ['status' => PbBudget::APPROVED, 'approved_at' => now()] : []));

        return $no;
    }

    public function test_only_approved_pre_budgets_are_offered_and_one_brings_its_contract_buyer_jobs_and_heads(): void
    {
        $draft = $this->preBudget(false);
        $no = $this->preBudget();

        $list = collect($this->as()->getJson('/api/v1/post-budget/pre-budgets')->assertOk()->json('data.pre_budgets'))->keyBy('budget_no');
        $this->assertTrue($list->has($no));
        $this->assertFalse($list->has($draft));
        $this->assertSame('NCL/C&A/050/JAN/27', $list[$no]['contract_no']);
        $this->assertNull($list[$no]['post_budget']);

        $this->as()->getJson('/api/v1/post-budget/pre-budgets/'.urlencode($draft))->assertStatus(422);
        $d = $this->as()->getJson('/api/v1/post-budget/pre-budgets/'.urlencode($no))->assertOk()->json('data');
        $this->assertSame('NCL/C&A/050/JAN/27', $d['contract_no']);
        $this->assertSame('C&A', $d['buyer']);
        $this->assertCount(1, $d['jobs']);
        $job = $d['jobs'][0];
        $this->assertSame('26NCL00001', $job['job_no']);
        $this->assertSame('2261582', $job['style']);
        $this->assertEquals(7000, $job['fob_value']); // 2000 pcs × 3.5
        $this->assertGreaterThan(0, $job['heads']['KNIT']);
        $this->assertGreaterThan(0, $job['heads']['DYE']);
        // CM = the pre-budget's CM alone (2000 pcs = 166.67 dz × $7), not CM + Other Utilities (user, 2026-12-07).
        $this->assertEqualsWithDelta(1166.67, $job['heads']['CM'], 0.01);
        $this->assertNull($job['heads']['WOVEN']); // nothing on it: blank, not 0
    }

    public function test_a_post_budget_saved_from_a_pre_budget_keeps_the_link_may_change_styles_and_is_made_once(): void
    {
        $no = $this->preBudget();
        $d = $this->as()->getJson('/api/v1/post-budget/pre-budgets/'.urlencode($no))->json('data');
        $jobs = array_map(fn ($j) => ['os_order_id' => $j['os_order_id'], 'job_no' => $j['job_no'], 'style' => $j['style'], 'qty' => $j['qty'], 'fob_value' => $j['fob_value'], 'heads' => $j['heads']], $d['jobs']);
        // A style the post-budget adds.
        $jobs[] = ['job_no' => '26NCL00002', 'style' => 'NEW-STYLE', 'qty' => 500, 'fob_value' => 1500, 'heads' => ['CM' => 300]];
        $body = ['pre_budget_no' => $no, 'contract_no' => $d['contract_no'], 'budget_date' => now('Asia/Dhaka')->toDateString(), 'jobs' => $jobs];

        $post = $this->as()->postJson('/api/v1/post-budget/budgets', $body)->assertCreated()->json('data.budget_no');
        $this->assertSame('PSB-'.substr($no, 3), $post); // the pre-budget's number: PB-CNA-1226-0001 → PSB-CNA-1226-0001 (user, 2026-12-07)
        $b = PsbBudget::query()->firstOrFail();
        $this->assertSame($no, $b->pre_budget_no);
        $this->assertSame(PbBudget::query()->where('budget_no', $no)->value('id'), $b->pre_budget_id);
        $this->assertSame('C&A', $b->buyer_name); // the pre-budget's buyer
        $this->assertSame(2, $b->jobs()->count());
        $show = $this->as()->getJson('/api/v1/post-budget/budgets/'.urlencode($post))->assertOk()->json('data');
        $this->assertSame($no, $show['pre_budget_no']);

        // The list marks it used; a second post-budget from it is refused.
        $list = collect($this->as()->getJson('/api/v1/post-budget/pre-budgets')->json('data.pre_budgets'))->keyBy('budget_no');
        $this->assertSame($post, $list[$no]['post_budget']);
        $this->as()->postJson('/api/v1/post-budget/budgets', ['jobs' => [['job_no' => '26NCL00009', 'qty' => 1, 'fob_value' => 1, 'heads' => []]]] + $body)
            ->assertStatus(422)->assertJsonValidationErrors('pre_budget_no');
        $this->assertSame(1, PsbBudget::query()->count());

        // Dropping a style later is an ordinary edit.
        $this->as()->patchJson('/api/v1/post-budget/budgets/'.urlencode($post), ['version' => $show['version'], 'jobs' => [$jobs[0]]] + $body)->assertOk();
        $this->assertSame(1, $b->jobs()->count());

        // Delete from the Budget List (user, 2026-12-07): it frees the pre-budget and its jobs for a new post-budget.
        $row = collect($this->as()->getJson('/api/v1/post-budget/budgets')->assertOk()->json('data'))->firstWhere('budget_no', $post);
        $this->assertTrue($row['deletable']);
        $this->assertFalse($row['has_issues']);
        $this->as()->deleteJson('/api/v1/post-budget/budgets/'.urlencode($post))->assertOk();
        $this->assertNull(collect($this->as()->getJson('/api/v1/post-budget/pre-budgets')->json('data.pre_budgets'))->keyBy('budget_no')[$no]['post_budget']);
        // Made again from it: the same number (a deleted budget no longer holds it).
        $this->assertSame($post, $this->as()->postJson('/api/v1/post-budget/budgets', $body)->assertCreated()->json('data.budget_no'));
    }

    public function test_a_draft_pre_budget_is_refused_and_a_budget_typed_by_hand_still_saves(): void
    {
        $draft = $this->preBudget(false);
        $buyer = \App\Modules\Merchandise\Models\Buyer::query()->value('id');
        $base = ['contract_no' => 'MANUAL/01', 'buyer_id' => $buyer, 'budget_date' => now('Asia/Dhaka')->toDateString(), 'jobs' => [['job_no' => 'M-1', 'qty' => 10, 'fob_value' => 100, 'heads' => ['CM' => 100]]]];

        $this->as()->postJson('/api/v1/post-budget/budgets', ['pre_budget_no' => $draft] + $base)->assertStatus(422)->assertJsonValidationErrors('pre_budget_no');
        // A head's error names the row and the head, not "jobs.0.heads.CM".
        $bad = $base;
        $bad['jobs'][0]['heads']['CM'] = -5;
        $msg = $this->as()->postJson('/api/v1/post-budget/budgets', $bad)->assertStatus(422)->json('errors')['jobs.0.heads.CM'][0];
        $this->assertStringContainsString('Row 1 CM', $msg);
        $this->as()->postJson('/api/v1/post-budget/budgets', $base)->assertCreated();
        $this->assertNull(PsbBudget::query()->firstOrFail()->pre_budget_id);
    }
}
