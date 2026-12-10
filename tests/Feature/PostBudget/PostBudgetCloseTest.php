<?php

declare(strict_types=1);

namespace Tests\Feature\PostBudget;

use App\Modules\Notification\Models\Notification;
use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PostBudget\Models\PsbBudgetLine;
use App\Modules\PreBudget\Models\PbBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\PreBudget\PreBudgetFixture;
use Tests\TestCase;

/**
 * Post-Budget step 7 (AnnotechERP 41, 2026-12-07): a pre-budget approved
 * tells its merchandiser to make the post-budget and waits in "Post-Budget to
 * Make" until one is made; a post-budget closed when its contract is done
 * takes no edit and no issue, and reopens.
 */
class PostBudgetCloseTest extends TestCase
{
    use PreBudgetFixture;
    use RefreshDatabase;

    public function test_an_approved_pre_budget_waits_and_a_closed_budget_takes_no_issue_till_reopened(): void
    {
        $id = $this->as()->postJson('/api/v1/pre-budget/requisitions', ['rows' => [['values' => ['job_no' => '26NCL00001'] + $this->knit()]]])->assertCreated()->json('data.rows.0.id');
        $pre = $this->as()->postJson('/api/v1/pre-budget/budgets', ['requisition_ids' => [$id]])->assertCreated()->json('data.budget_no');
        $this->as()->putJson('/api/v1/pre-budget/budgets/'.urlencode($pre).'/costing', [
            'dollar_rate' => 122, 'complete' => true, 'fabrics' => [['fabrication' => 'Single Jersey 160 GSM', 'knit_rate' => 25, 'dye_rate' => 150]],
            'styles' => [['style' => '2261582', 'cm_per_dz' => 7]],
        ])->assertOk();
        $pb = PbBudget::query()->where('budget_no', $pre)->sole();
        $pb->forceFill(['contract_no' => 'NCL/C&A/080/JAN/27', 'status' => PbBudget::PENDING])->save();

        // Approved: its merchandiser is told; it waits in the list (and on the Dashboard).
        $pb->onApprovalDecided('APPROVED');
        $this->assertTrue(Notification::query()->where('event_type', 'PSB_POST_NEEDED')->exists());
        $rows = $this->as()->getJson('/api/v1/post-budget/pre-budgets/awaiting')->assertOk()->json('data.rows');
        $this->assertSame([$pre], array_column($rows, 'budget_no'));
        $this->assertSame(['26NCL00001'], $rows[0]['jobs']);
        $this->assertSame(0, $rows[0]['days']);
        $this->assertSame(1, $this->as()->getJson('/api/v1/post-budget/dashboard')->json('data.awaiting'));

        // Made: it leaves the list.
        $d = $this->as()->getJson('/api/v1/post-budget/pre-budgets/'.urlencode($pre))->json('data');
        $j = $d['jobs'][0];
        $post = $this->as()->postJson('/api/v1/post-budget/budgets', ['pre_budget_no' => $pre, 'contract_no' => $d['contract_no'], 'budget_date' => now('Asia/Dhaka')->toDateString(),
            'jobs' => [['job_no' => $j['job_no'], 'style' => $j['style'], 'pre_key' => $j['pre_key'], 'qty' => $j['qty'], 'fob_value' => $j['fob_value'], 'heads' => $j['heads']]]])->assertCreated()->json('data.budget_no');
        $this->assertCount(0, $this->as()->getJson('/api/v1/post-budget/pre-budgets/awaiting')->json('data.rows'));

        // Closed: no edit, no issue; the log keeps what was still to issue.
        $cm = PsbBudgetLine::query()->where('head', 'CM')->sole();
        $issue = fn () => $this->as()->postJson('/api/v1/post-budget/issues', ['contract_no' => $d['contract_no'], 'issue_date' => now('Asia/Dhaka')->toDateString(), 'lines' => [['line_id' => $cm->id, 'usd' => 10]]]);
        $show = $this->as()->getJson('/api/v1/post-budget/budgets/'.urlencode($post))->json('data');
        $this->assertTrue($show['can_close']);
        $closed = $this->as()->postJson('/api/v1/post-budget/budgets/'.urlencode($post).'/close', ['reason' => 'Shipped'])->assertOk()->json('data');
        $this->assertSame(['CLOSED', false, true], [$closed['status'], $closed['editable'], $closed['can_reopen']]);
        $this->assertSame('CLOSED', PsbBudget::query()->sole()->status);
        $issue()->assertUnprocessable();
        $this->as()->patchJson('/api/v1/post-budget/budgets/'.urlencode($post), ['version' => $closed['version'], 'contract_no' => $d['contract_no'], 'budget_date' => $closed['budget_date'], 'jobs' => [['job_no' => $j['job_no'], 'qty' => 1]]])
            ->assertUnprocessable()->assertJsonValidationErrors('budget');
        $this->as()->postJson('/api/v1/post-budget/budgets/'.urlencode($post).'/close')->assertUnprocessable();
        $this->assertSame('Closed', PsbBudget::query()->sole()->values['status'] ?? null); // the Statement row shows it

        // Reopened: issue again.
        $this->as()->postJson('/api/v1/post-budget/budgets/'.urlencode($post).'/reopen')->assertOk()->assertJsonPath('data.status', 'OPEN');
        $issue()->assertCreated();
    }
}
