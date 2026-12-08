<?php

declare(strict_types=1);

namespace Tests\Feature\PostBudget;

use App\Modules\Notification\Models\Notification;
use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PostBudget\Models\PsbBudgetLine;
use App\Modules\PostBudget\Models\PsbRevision;
use App\Modules\PreBudget\Models\PbBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\PreBudget\PreBudgetFixture;
use Tests\TestCase;

/**
 * A post-budget follows its pre-budget's revise (AnnotechERP 41 step 6, user
 * 2026-12-07): while the pre-budget's revision is a draft issue is held;
 * once approved the merchandiser is told and issue stays held; the revise
 * shows each head now / pre before / pre after / change / after (now +
 * change, hand changes kept); saving keeps the old revision, numbers the
 * budget -R1, follows the new pre-budget figures and opens issue again.
 */
class PostBudgetReviseTest extends TestCase
{
    use PreBudgetFixture;
    use RefreshDatabase;

    private function costing(string $no, float $cm): void
    {
        $this->as()->putJson('/api/v1/pre-budget/budgets/'.urlencode($no).'/costing', [
            'dollar_rate' => 122, 'complete' => true,
            'fabrics' => [['fabrication' => 'Single Jersey 160 GSM', 'knit_rate' => 25, 'dye_rate' => 150]],
            'styles' => [['style' => '2261582', 'cm_per_dz' => $cm]],
        ])->assertOk();
    }

    public function test_the_post_budget_follows_the_pre_budgets_revise(): void
    {
        // An approved pre-budget (2000 pcs, CM $7/dz = 1166.67) and its post-budget with CM raised by hand by 100.
        $id = $this->as()->postJson('/api/v1/pre-budget/requisitions', ['rows' => [['values' => ['job_no' => '26NCL00001'] + $this->knit()]]])->assertCreated()->json('data.rows.0.id');
        $pre = $this->as()->postJson('/api/v1/pre-budget/budgets', ['requisition_ids' => [$id]])->assertCreated()->json('data.budget_no');
        $this->costing($pre, 7);
        PbBudget::query()->where('budget_no', $pre)->update(['contract_no' => 'NCL/C&A/070/JAN/27', 'status' => PbBudget::APPROVED, 'approved_at' => now()]);
        $d = $this->as()->getJson('/api/v1/post-budget/pre-budgets/'.urlencode($pre))->json('data');
        $j = $d['jobs'][0];
        $heads = $j['heads'];
        $heads['CM'] = round($heads['CM'] + 100, 2);
        $post = $this->as()->postJson('/api/v1/post-budget/budgets', ['pre_budget_no' => $pre, 'contract_no' => $d['contract_no'], 'budget_date' => now('Asia/Dhaka')->toDateString(),
            'jobs' => [['job_no' => $j['job_no'], 'style' => $j['style'], 'pre_key' => $j['pre_key'], 'qty' => $j['qty'], 'fob_value' => $j['fob_value'], 'heads' => $heads]]])->assertCreated()->json('data.budget_no');
        $cm = PsbBudgetLine::query()->where('head', 'CM')->sole();
        $issue = fn () => $this->as()->postJson('/api/v1/post-budget/issues', ['contract_no' => $d['contract_no'], 'issue_date' => now('Asia/Dhaka')->toDateString(), 'lines' => [['line_id' => $cm->id, 'usd' => 10]]]);
        $issue()->assertCreated();

        // The pre-budget revised: R1 a draft — issue held.
        $r1 = $this->as()->postJson('/api/v1/pre-budget/budgets/'.urlencode($pre).'/revise')->assertCreated()->json('data.budget_no');
        $show = $this->as()->getJson('/api/v1/post-budget/budgets/'.urlencode($post))->json('data');
        $this->assertSame('revising', $show['pre_revision']['state']);
        $this->assertSame($r1, $show['pre_revision']['pre_no']);
        $issue()->assertUnprocessable()->assertJsonValidationErrors('lines');
        $this->assertTrue(collect($this->as()->getJson('/api/v1/post-budget/issue/contract?contract='.urlencode($d['contract_no']))->json('data.items'))->firstWhere('head', 'CM')['lines'][0]['held']);
        $this->as()->getJson('/api/v1/post-budget/budgets/'.urlencode($post).'/revise')->assertUnprocessable();

        // R1: CM $9/dz (1500), approved — the merchandiser is told; issue still held.
        $this->costing($r1, 9);
        $rev = PbBudget::query()->where('budget_no', $pre)->where('revision_no', 1)->sole();
        $rev->forceFill(['status' => PbBudget::PENDING])->save();
        $rev->onApprovalDecided('APPROVED');
        $this->assertTrue(Notification::query()->where('event_type', 'PSB_REVISE_NEEDED')->exists());
        $this->assertSame('ready', $this->as()->getJson('/api/v1/post-budget/budgets/'.urlencode($post))->json('data.pre_revision.state'));
        $issue()->assertUnprocessable();
        // R1 approved is offered as used: the post-budget made from R0 follows it, no second one.
        $this->assertSame($post, collect($this->as()->getJson('/api/v1/post-budget/pre-budgets')->json('data.pre_budgets'))->firstWhere('budget_no', $r1)['post_budget']);

        // The revise: CM now 1266.67, pre 1166.67 → 1500, change +333.33, after 1600 (the hand change kept).
        $p = $this->as()->getJson('/api/v1/post-budget/budgets/'.urlencode($post).'/revise')->assertOk()->json('data');
        $x = $p['jobs'][0]['heads']['CM'];
        $this->assertEqualsWithDelta(1266.67, $x['now'], 0.01);
        $this->assertEqualsWithDelta(1166.67, $x['pre_old'], 0.01);
        $this->assertEqualsWithDelta(1500, $x['pre_new'], 0.01);
        $this->assertEqualsWithDelta(333.33, $x['change'], 0.01);
        $this->assertEqualsWithDelta(1600, $x['next'], 0.01);
        $this->assertSame($post.'-R1', $p['next_label']);

        $jobs = array_map(fn ($r) => ['job_no' => $r['job_no'], 'styles' => $r['styles'], 'style' => implode(', ', $r['styles']), 'pre_keys' => $r['pre_keys'],
            'qty' => $r['qty']['next'], 'fob_value' => $r['fob_value']['next'], 'heads' => array_map(fn ($h) => $h['next'], $r['heads'])], $p['jobs']);
        $done = $this->as()->postJson('/api/v1/post-budget/budgets/'.urlencode($post).'/revise', ['version' => $p['version'], 'contract_no' => $p['contract_no'], 'budget_date' => $p['budget_date'], 'jobs' => $jobs])
            ->assertOk()->json('data.budget_no');
        $this->assertSame($post.'-R1', $done);

        // Kept: the old revision; the budget follows R1 (its figures for Pre vs Post), its issue kept, issue open again.
        $b = PsbBudget::query()->sole();
        $this->assertSame([1, $r1, $r1], [$b->revision_no, $b->pre_budget_no, $b->pre_snapshot['pre_budget_no']]);
        $this->assertEqualsWithDelta(1600, PsbBudgetLine::query()->where('head', 'CM')->sole()->usd, 0.01);
        $this->assertSame([0, $post], [PsbRevision::query()->sole()->revision_no, PsbRevision::query()->sole()->label]);
        $this->assertNull($this->as()->getJson('/api/v1/post-budget/budgets/'.urlencode($done))->json('data.pre_revision'));
        $issue()->assertCreated();
        $revs = $this->as()->getJson('/api/v1/post-budget/budgets/'.urlencode($done).'/revisions')->assertOk()->json('data');
        $this->assertCount(1, $revs['revisions']);
        $this->assertEqualsWithDelta(1266.67, $revs['revisions'][0]['totals']['CM'], 0.01);
        $this->assertEqualsWithDelta(1600, $revs['current']['totals']['CM'], 0.01);
        $cmp = $this->as()->getJson('/api/v1/post-budget/reports/compare/'.urlencode($done))->json('data');
        $this->assertEqualsWithDelta(1500, $cmp['h']['CM']['pre'], 0.01);
        $this->assertEqualsWithDelta(20, $cmp['h']['CM']['issued'], 0.01);
    }
}
