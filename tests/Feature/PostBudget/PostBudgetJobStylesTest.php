<?php

declare(strict_types=1);

namespace Tests\Feature\PostBudget;

use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PostBudget\Models\PsbBudgetJob;
use App\Modules\PreBudget\Models\PbBudget;
use App\Modules\PreBudget\Models\PbChange;
use App\Modules\PreBudget\Models\PbRequisition;
use App\Shared\Formula\Formula;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\PreBudget\PreBudgetFixture;
use Tests\TestCase;

/**
 * Job No missing in the Pre-Budget (AnnotechERP 41 step 5b, user
 * 2026-12-07): a pre-budget made with styles only; the post-budget gives the
 * Job No (typed), one job holding several styles; the rows become one job,
 * linked to their pre rows (Pre vs Post matches through it); the Job No is
 * written back into the pre-budget's requisitions and follows a later change;
 * a Job No the pre-budget already gives is fixed; one style, one job.
 */
class PostBudgetJobStylesTest extends TestCase
{
    use PreBudgetFixture;
    use RefreshDatabase;

    /** An approved pre-budget of two styles; Job No given only when asked. */
    private function preBudget(?string $job = null): string
    {
        $ids = [];
        foreach (['2261582', '2261583'] as $style) {
            $ids[] = $this->as()->postJson('/api/v1/pre-budget/requisitions', ['rows' => [['values' => ['style' => $style] + ($job ? ['job_no' => $job] : []) + $this->knit()]]])->assertCreated()->json('data.rows.0.id');
        }
        $no = $this->as()->postJson('/api/v1/pre-budget/budgets', ['requisition_ids' => $ids])->assertCreated()->json('data.budget_no');
        $this->as()->putJson("/api/v1/pre-budget/budgets/{$no}/costing", [
            'dollar_rate' => 122, 'complete' => true,
            'fabrics' => [['fabrication' => 'Single Jersey 160 GSM', 'knit_rate' => 25, 'dye_rate' => 150]],
            'styles' => [['style' => '2261582', 'cm_per_dz' => 7], ['style' => '2261583', 'cm_per_dz' => 8]],
        ])->assertOk();
        PbBudget::query()->where('budget_no', $no)->update(['contract_no' => 'NCL/C&A/060/JAN/27', 'status' => PbBudget::APPROVED, 'approved_at' => now()]);

        return $no;
    }

    /** @param  array<string, mixed>  $d  the pre-budget as the picker gives it */
    private function body(array $d, string $pre, array $jobNos): array
    {
        $jobs = [];
        foreach ($d['jobs'] as $i => $j) {
            $jobs[] = ['job_no' => $jobNos[$i], 'style' => $j['style'], 'pre_key' => $j['pre_key'], 'qty' => $j['qty'], 'fob_value' => $j['fob_value'], 'heads' => $j['heads']];
        }

        return ['pre_budget_no' => $pre, 'contract_no' => $d['contract_no'], 'budget_date' => now('Asia/Dhaka')->toDateString(), 'jobs' => $jobs];
    }

    public function test_two_styles_one_typed_job_link_and_write_the_job_back(): void
    {
        $pre = $this->preBudget();
        $d = $this->as()->getJson('/api/v1/post-budget/pre-budgets/'.urlencode($pre))->assertOk()->json('data');
        // A row per style, no Job No, free to type.
        $this->assertCount(2, $d['jobs']);
        $this->assertSame(['STYLE:2261582', 'STYLE:2261583'], array_column($d['jobs'], 'pre_key'));
        $this->assertSame([null, null], array_column($d['jobs'], 'job_no'));
        $this->assertSame([false, false], array_column($d['jobs'], 'job_locked'));

        // A row without a Job No is refused.
        $this->as()->postJson('/api/v1/post-budget/budgets', $this->body($d, $pre, ['26NCL00500', '']))->assertUnprocessable()->assertJsonValidationErrors('jobs.1.job_no');

        // Both styles on one job: one job, the styles listed, everything added up.
        $post = $this->as()->postJson('/api/v1/post-budget/budgets', $this->body($d, $pre, ['26NCL00500', '26ncl00500 ']))->assertCreated()->json('data.budget_no');
        $job = PsbBudgetJob::query()->sole();
        $this->assertSame('26NCL00500', $job->job_no);
        $this->assertSame(['2261582', '2261583'], $job->styles);
        $this->assertSame('2261582, 2261583', $job->style);
        $this->assertSame(['STYLE:2261582', 'STYLE:2261583'], $job->pre_keys);
        $this->assertEqualsWithDelta($d['jobs'][0]['heads']['CM'] + $d['jobs'][1]['heads']['CM'], $job->lines()->where('head', 'CM')->value('usd'), 0.01);

        // The Job No is written back into the pre-budget's requisitions, logged there.
        $jobs = PbRequisition::query()->get()->map(fn ($r) => Formula::text($r->values['job_no'] ?? ''))->unique()->values()->all();
        $this->assertSame(['26NCL00500'], $jobs);
        $this->assertSame(2, PbChange::query()->where('kind', 'EDIT')->where('column_key', 'job_no')->count());

        // Pre vs Post matches the job with both styles' pre figures: nothing only in pre or only in post.
        $one = $this->as()->getJson('/api/v1/post-budget/reports/compare/'.urlencode($post))->assertOk()->json('data');
        $this->assertCount(1, $one['jobs']);
        $this->assertTrue($one['jobs'][0]['in_pre']);
        $this->assertEqualsWithDelta($one['jobs'][0]['h']['CM']['pre'], $one['jobs'][0]['h']['CM']['post'], 0.01);

        // The job reopens as one row with its styles; changing its Job No moves the written-back ones too.
        $show = $this->as()->getJson('/api/v1/post-budget/budgets/'.urlencode($post))->json('data');
        $this->assertSame(['2261582', '2261583'], $show['jobs'][0]['styles']);
        $this->assertFalse($show['jobs'][0]['job_locked']);
        $row = $show['jobs'][0];
        $heads = array_map(fn ($v) => $v ?: null, array_intersect_key($row['heads'], array_flip(['YARN', 'WOVEN', 'KNIT', 'DYE', 'AOP', 'EMB', 'CM'])));
        $this->as()->patchJson('/api/v1/post-budget/budgets/'.urlencode($post), ['version' => $show['version'], 'contract_no' => $show['contract_no'], 'budget_date' => $show['budget_date'],
            'jobs' => [['job_no' => '26NCL00501', 'style' => $row['style'], 'styles' => $row['styles'], 'pre_keys' => $row['pre_keys'], 'qty' => $row['qty'], 'fob_value' => $row['fob_value'], 'heads' => $heads]]])->assertOk();
        $this->assertSame(['26NCL00501'], PbRequisition::query()->get()->map(fn ($r) => Formula::text($r->values['job_no'] ?? ''))->unique()->values()->all());
        $this->assertSame(['26NCL00501'], PsbBudget::query()->sole()->jobs()->pluck('job_no')->all());
    }

    public function test_a_job_the_pre_budget_gives_is_fixed_and_a_style_goes_on_one_job(): void
    {
        $pre = $this->preBudget('26NCL00600');
        $d = $this->as()->getJson('/api/v1/post-budget/pre-budgets/'.urlencode($pre))->json('data');
        $this->assertSame(['26NCL00600', '26NCL00600'], array_column($d['jobs'], 'job_no'));
        $this->assertSame([true, true], array_column($d['jobs'], 'job_locked'));

        // Another Job No than the pre-budget's is refused.
        $this->as()->postJson('/api/v1/post-budget/budgets', $this->body($d, $pre, ['26NCL00600', '26NCL00999']))->assertUnprocessable()->assertJsonValidationErrors('jobs.1.job_no');
        // A split onto a Job No the pre-budget does not give is refused too (a split itself is allowed, 2026-12-23).
        $twice = $this->body($d, $pre, ['26NCL00600', '26NCL00600']);
        $twice['jobs'][] = ['job_no' => 'EXTRA-1', 'style' => '2261582', 'pre_key' => 'STYLE:2261582', 'qty' => 1, 'fob_value' => 1, 'heads' => []];
        $this->as()->postJson('/api/v1/post-budget/budgets', $twice)->assertUnprocessable()->assertJsonValidationErrors('jobs.2.job_no');

        // As given: one job of two styles; the requisitions keep their own Job No (nothing written back).
        $this->as()->postJson('/api/v1/post-budget/budgets', $this->body($d, $pre, ['26NCL00600', '26NCL00600']))->assertCreated();
        $this->assertSame(['2261582', '2261583'], PsbBudgetJob::query()->sole()->styles);
        $this->assertSame(0, PbChange::query()->where('column_key', 'job_no')->where('kind', 'EDIT')->count());
        $this->assertNull(PsbBudget::query()->sole()->job_writes);
    }
}
