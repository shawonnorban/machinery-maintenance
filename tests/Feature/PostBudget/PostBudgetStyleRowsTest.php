<?php

declare(strict_types=1);

namespace Tests\Feature\PostBudget;

use App\Modules\PostBudget\Models\PsbBudgetJob;
use App\Modules\PostBudget\Models\PsbBudgetLine;
use App\Modules\PreBudget\Models\PbBudget;
use App\Modules\PreBudget\Models\PbRequisition;
use App\Shared\Formula\Formula;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\PreBudget\PreBudgetFixture;
use Tests\TestCase;

/**
 * Each style of a job with its own figures (AnnotechERP 41, user
 * 2026-12-23): a job holding several styles keeps a row per style — its Qty,
 * Value and head USD as typed — and the totals on the job (issue, Pre vs Post
 * and the reports go by job). A job saved as one row of several pre-budget
 * styles is split by the pre-budget's figures; a revise gives each style its
 * own change.
 */
class PostBudgetStyleRowsTest extends TestCase
{
    use PreBudgetFixture;
    use RefreshDatabase;

    private const MANUAL = ['YARN', 'WOVEN', 'KNIT', 'DYE', 'AOP', 'EMB', 'CM'];

    private function costing(string $no, float $cm1, float $cm2): void
    {
        $this->as()->putJson('/api/v1/pre-budget/budgets/'.urlencode($no).'/costing', [
            'dollar_rate' => 122, 'complete' => true,
            'fabrics' => [['fabrication' => 'Single Jersey 160 GSM', 'knit_rate' => 25, 'dye_rate' => 150]],
            'styles' => [['style' => '2261582', 'cm_per_dz' => $cm1], ['style' => '2261583', 'cm_per_dz' => $cm2]],
        ])->assertOk();
    }

    /** An approved pre-budget of two styles, no Job No: CM $7 and $8 a dozen. */
    private function preBudget(): string
    {
        $ids = [];
        foreach (['2261582', '2261583'] as $style) {
            $ids[] = $this->as()->postJson('/api/v1/pre-budget/requisitions', ['rows' => [['values' => ['style' => $style] + $this->knit()]]])->assertCreated()->json('data.rows.0.id');
        }
        $no = $this->as()->postJson('/api/v1/pre-budget/budgets', ['requisition_ids' => $ids])->assertCreated()->json('data.budget_no');
        $this->costing($no, 7, 8);
        PbBudget::query()->where('budget_no', $no)->update(['contract_no' => 'NCL/C&A/080/JAN/27', 'status' => PbBudget::APPROVED, 'approved_at' => now()]);

        return $no;
    }

    /** Both styles on one job, as the pre-budget gives them; `$cmUp` added by hand to the second style's CM. */
    private function make(string $pre, float $cmUp = 0): array
    {
        $d = $this->as()->getJson('/api/v1/post-budget/pre-budgets/'.urlencode($pre))->assertOk()->json('data');
        $jobs = [];
        foreach ($d['jobs'] as $i => $j) {
            $heads = $j['heads'];
            if ($i === 1) {
                $heads['CM'] = round($heads['CM'] + $cmUp, 2);
            }
            $jobs[] = ['job_no' => '26NCL00700', 'style' => $j['style'], 'pre_key' => $j['pre_key'], 'qty' => $j['qty'], 'fob_value' => $j['fob_value'], 'heads' => $heads];
        }
        $post = $this->as()->postJson('/api/v1/post-budget/budgets', ['pre_budget_no' => $pre, 'contract_no' => $d['contract_no'], 'budget_date' => now('Asia/Dhaka')->toDateString(), 'jobs' => $jobs])
            ->assertCreated()->json('data.budget_no');

        return [$post, $d];
    }

    public function test_each_style_keeps_its_own_figures_and_the_job_the_total(): void
    {
        [$post, $d] = $this->make($this->preBudget(), 50);
        [$a, $b] = $d['jobs'];

        // One job; a row per style with what was typed on it; the job's CM is the two added up.
        $job = PsbBudgetJob::query()->sole();
        $rows = $job->style_rows;
        $this->assertCount(2, $rows);
        $this->assertSame(['2261582', '2261583'], array_column($rows, 'style'));
        $this->assertSame([['STYLE:2261582'], ['STYLE:2261583']], array_column($rows, 'pre_keys'));
        $this->assertEqualsWithDelta($a['qty'], $rows[0]['qty'], 0.001);
        $this->assertEqualsWithDelta($b['fob_value'], $rows[1]['fob_value'], 0.01);
        $this->assertEqualsWithDelta($a['heads']['CM'], $rows[0]['heads']['CM'], 0.01);
        $this->assertEqualsWithDelta($b['heads']['CM'] + 50, $rows[1]['heads']['CM'], 0.01);
        $this->assertEqualsWithDelta($a['qty'] + $b['qty'], $job->qty, 0.001);
        $this->assertEqualsWithDelta($a['heads']['CM'] + $b['heads']['CM'] + 50, PsbBudgetLine::query()->where('head', 'CM')->sole()->usd, 0.01);

        // The screen gets the rows back.
        $show = $this->as()->getJson('/api/v1/post-budget/budgets/'.urlencode($post))->json('data');
        $this->assertCount(1, $show['jobs']);
        $this->assertCount(2, $show['jobs'][0]['rows']);
        $this->assertEqualsWithDelta($b['heads']['CM'] + 50, $show['jobs'][0]['rows'][1]['heads']['CM'], 0.01);

        // A job saved before (one row holding both styles) is split by the pre-budget's figures; the hand change goes on the style with the larger Value.
        PsbBudgetJob::query()->update(['style_rows' => null]);
        $row = $show['jobs'][0];
        $heads = array_map(fn ($v) => $v ?: null, array_intersect_key($row['heads'], array_flip(self::MANUAL)));
        $this->as()->patchJson('/api/v1/post-budget/budgets/'.urlencode($post), ['version' => $show['version'], 'contract_no' => $show['contract_no'], 'budget_date' => $show['budget_date'],
            'jobs' => [['job_no' => $row['job_no'], 'style' => $row['style'], 'styles' => $row['styles'], 'pre_keys' => $row['pre_keys'], 'qty' => $row['qty'], 'fob_value' => $row['fob_value'], 'heads' => $heads]]])->assertOk();
        $rows = PsbBudgetJob::query()->sole()->style_rows;
        $this->assertCount(2, $rows);
        $this->assertSame(['2261582', '2261583'], array_column($rows, 'style'));
        $this->assertEqualsWithDelta($a['fob_value'], $rows[0]['fob_value'], 0.01);
        $this->assertEqualsWithDelta($b['fob_value'], $rows[1]['fob_value'], 0.01);
        $this->assertEqualsWithDelta($a['heads']['CM'] + $b['heads']['CM'] + 50, $rows[0]['heads']['CM'] + $rows[1]['heads']['CM'], 0.01);
        $this->assertNull($rows[0]['heads']['YARN']);
    }

    public function test_a_head_the_pre_budget_has_nothing_on_takes_no_value(): void
    {
        $pre = $this->preBudget();
        $d = $this->as()->getJson('/api/v1/post-budget/pre-budgets/'.urlencode($pre))->json('data');
        // The knit fixture has no yarn bought in, no woven fabric and no AOP: those heads come blank.
        $this->assertNull($d['jobs'][0]['heads']['WOVEN']);
        $jobs = array_map(fn ($j) => ['job_no' => '26NCL00720', 'style' => $j['style'], 'pre_key' => $j['pre_key'], 'qty' => $j['qty'], 'fob_value' => $j['fob_value'], 'heads' => $j['heads']], $d['jobs']);
        $jobs[1]['heads']['WOVEN'] = 100;
        $body = ['pre_budget_no' => $pre, 'contract_no' => $d['contract_no'], 'budget_date' => now('Asia/Dhaka')->toDateString(), 'jobs' => $jobs];
        $this->as()->postJson('/api/v1/post-budget/budgets', $body)->assertUnprocessable()->assertJsonValidationErrors('jobs.1.heads.WOVEN');

        // Blank (or 0) it is saved; the screen is told which heads each style has.
        $body['jobs'][1]['heads']['WOVEN'] = 0;
        $post = $this->as()->postJson('/api/v1/post-budget/budgets', $body)->assertCreated()->json('data.budget_no');
        $heads = $this->as()->getJson('/api/v1/post-budget/budgets/'.urlencode($post))->json('data.pre_heads');
        $this->assertContains('CM', $heads[$d['jobs'][0]['pre_key']]);
        $this->assertNotContains('WOVEN', $heads[$d['jobs'][0]['pre_key']]);
    }

    public function test_one_style_split_over_two_jobs(): void
    {
        $pre = $this->preBudget();
        $d = $this->as()->getJson('/api/v1/post-budget/pre-budgets/'.urlencode($pre))->json('data');
        [$a, $b] = $d['jobs'];
        $third = fn ($v) => $v === null ? null : round($v / 3, 2);
        $rest = fn ($v) => $v === null ? null : round($v - round($v / 3, 2), 2);
        // Style A: two thirds on job 710, a third on job 711; style B on job 710.
        $jobs = [
            ['job_no' => '26NCL00710', 'style' => $a['style'], 'pre_key' => $a['pre_key'], 'qty' => $a['qty'] - round($a['qty'] / 3, 3), 'fob_value' => $rest($a['fob_value']), 'heads' => array_map($rest, $a['heads'])],
            ['job_no' => '26NCL00711', 'style' => $a['style'], 'pre_key' => $a['pre_key'], 'qty' => round($a['qty'] / 3, 3), 'fob_value' => $third($a['fob_value']), 'heads' => array_map($third, $a['heads'])],
            ['job_no' => '26NCL00710', 'style' => $b['style'], 'pre_key' => $b['pre_key'], 'qty' => $b['qty'], 'fob_value' => $b['fob_value'], 'heads' => $b['heads']],
        ];
        $post = $this->as()->postJson('/api/v1/post-budget/budgets', ['pre_budget_no' => $pre, 'contract_no' => $d['contract_no'], 'budget_date' => now('Asia/Dhaka')->toDateString(), 'jobs' => $jobs])
            ->assertCreated()->json('data.budget_no');

        // Two jobs; the style on both, linked to its pre row on both.
        $byJob = PsbBudgetJob::query()->get()->keyBy('job_no');
        $this->assertSame([$a['pre_key'], $b['pre_key']], $byJob['26NCL00710']->pre_keys);
        $this->assertSame([$a['pre_key']], $byJob['26NCL00711']->pre_keys);

        // The requisition of style A gets both Job Nos, style B its one.
        $reqJobs = PbRequisition::query()->get()->mapWithKeys(fn ($r) => [Formula::text($r->values['style'] ?? '') => $r->values['job_no'] ?? null]);
        $this->assertSame(['26NCL00710', '26NCL00711'], $reqJobs[$a['style']]);
        $this->assertSame(['26NCL00710'], $reqJobs[$b['style']]);

        // Pre vs Post: job 711 has a third of style A's pre figures; nothing only in pre or post; the pre total is the whole pre-budget.
        $cmp = $this->as()->getJson('/api/v1/post-budget/reports/compare/'.urlencode($post))->assertOk()->json('data');
        $this->assertCount(2, $cmp['jobs']);
        $this->assertTrue(collect($cmp['jobs'])->every(fn ($j) => $j['in_pre'] && $j['in_post']));
        $j711 = collect($cmp['jobs'])->firstWhere('job_no', '26NCL00711');
        $this->assertEqualsWithDelta($a['heads']['CM'] / 3, $j711['h']['CM']['pre'], 0.05);
        $this->assertEqualsWithDelta($a['heads']['CM'] + $b['heads']['CM'], $cmp['h']['CM']['pre'], 0.05);

        // R1 raises style A's CM $7 → $10 a dozen: job 711 gets a third of the change, job 710 the rest.
        $r1 = $this->as()->postJson('/api/v1/pre-budget/budgets/'.urlencode($pre).'/revise')->assertCreated()->json('data.budget_no');
        $this->costing($r1, 10, 8);
        $rev = PbBudget::query()->where('budget_no', $pre)->where('revision_no', 1)->sole();
        $rev->forceFill(['status' => PbBudget::PENDING])->save();
        $rev->onApprovalDecided('APPROVED');
        $p = $this->as()->getJson('/api/v1/post-budget/budgets/'.urlencode($post).'/revise')->assertOk()->json('data');
        $this->assertCount(2, $p['jobs']);
        $change = $a['heads']['CM'] * 3 / 7;
        $x711 = collect($p['jobs'])->firstWhere('job_no', '26NCL00711')['heads']['CM'];
        $this->assertEqualsWithDelta($change / 3, $x711['change'], 0.05);
        $x710 = collect($p['jobs'])->firstWhere('job_no', '26NCL00710')['heads']['CM'];
        $this->assertEqualsWithDelta($change * 2 / 3, $x710['change'], 0.05);
        $sent = array_map(fn ($r) => ['job_no' => $r['job_no'], 'styles' => $r['styles'], 'style' => implode(', ', $r['styles']), 'pre_keys' => $r['pre_keys'],
            'qty' => $r['qty']['next'], 'fob_value' => $r['fob_value']['next'], 'heads' => array_map(fn ($h) => $h['next'], $r['heads'])], $p['jobs']);
        $this->as()->postJson('/api/v1/post-budget/budgets/'.urlencode($post).'/revise', ['version' => $p['version'], 'contract_no' => $p['contract_no'], 'budget_date' => $p['budget_date'], 'jobs' => $sent])->assertOk();
        // Job 710's style rows: style A gets its two thirds of the change, style B none.
        $rows = PsbBudgetJob::query()->where('job_no', '26NCL00710')->sole()->style_rows;
        $this->assertEqualsWithDelta($rest($a['heads']['CM']) + $change * 2 / 3, $rows[0]['heads']['CM'], 0.05);
        $this->assertEqualsWithDelta($b['heads']['CM'], $rows[1]['heads']['CM'], 0.05);
    }

    public function test_a_revise_gives_each_style_its_own_change(): void
    {
        $pre = $this->preBudget();
        [$post, $d] = $this->make($pre);
        [$a, $b] = $d['jobs'];

        // R1: only the second style's CM changes, $8 → $10 a dozen.
        $r1 = $this->as()->postJson('/api/v1/pre-budget/budgets/'.urlencode($pre).'/revise')->assertCreated()->json('data.budget_no');
        $this->costing($r1, 7, 10);
        $rev = PbBudget::query()->where('budget_no', $pre)->where('revision_no', 1)->sole();
        $rev->forceFill(['status' => PbBudget::PENDING])->save();
        $rev->onApprovalDecided('APPROVED');

        $p = $this->as()->getJson('/api/v1/post-budget/budgets/'.urlencode($post).'/revise')->assertOk()->json('data');
        $jobs = array_map(fn ($r) => ['job_no' => $r['job_no'], 'styles' => $r['styles'], 'style' => implode(', ', $r['styles']), 'pre_keys' => $r['pre_keys'],
            'qty' => $r['qty']['next'], 'fob_value' => $r['fob_value']['next'], 'heads' => array_map(fn ($h) => $h['next'], $r['heads'])], $p['jobs']);
        $this->as()->postJson('/api/v1/post-budget/budgets/'.urlencode($post).'/revise', ['version' => $p['version'], 'contract_no' => $p['contract_no'], 'budget_date' => $p['budget_date'], 'jobs' => $jobs])->assertOk();

        // The first style keeps its CM; the second gets the whole change; the job is the two added up.
        $rows = PsbBudgetJob::query()->sole()->style_rows;
        $this->assertCount(2, $rows);
        $this->assertEqualsWithDelta($a['heads']['CM'], $rows[0]['heads']['CM'], 0.01);
        $this->assertEqualsWithDelta($b['heads']['CM'] * 10 / 8, $rows[1]['heads']['CM'], 0.02);
        $this->assertEqualsWithDelta($rows[0]['heads']['CM'] + $rows[1]['heads']['CM'], PsbBudgetLine::query()->where('head', 'CM')->sole()->usd, 0.01);
    }
}
