<?php

declare(strict_types=1);

namespace Tests\Feature\PostBudget;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Merchandise\Models\Buyer;
use App\Modules\Merchandise\Models\BuyerUserPermission;
use App\Modules\OrderSummary\Models\OsOrder;
use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PostBudget\Models\PsbBudgetLine;
use App\Modules\PostBudget\Models\PsbChange;
use App\Modules\Tenancy\Models\Company;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\TenantFixture;
use Tests\TestCase;

/**
 * Post-Budget step 1 (AnnotechERP 41, plan 2026-12-06): a contract's jobs
 * from Order Summary, a budget saved with each head's USD per job, a job in
 * one open budget at a time, edits logged, the merchandiser's buyer scope, a
 * contract typed by hand, and delete.
 */
class PostBudgetBudgetTest extends TestCase
{
    use RefreshDatabase;

    private Company $delta;

    private User $owner;

    private User $merchant;

    private int $ssl = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->delta = TenantFixture::company('Delta Apparels Ltd', 'DAL');
        TenantFixture::actingAsTenant($this->delta);
        $this->owner = TenantFixture::user($this->delta, 'COMPANY_OWNER', 'owner@delta.test');
        // A merchandiser of Next only (Merchandising Team scope).
        Role::query()->whereNull('company_id')->where('name', 'VIEWER')->firstOrFail()->givePermissionTo(['postbudget.view', 'postbudget.create', 'postbudget.update']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->merchant = TenantFixture::user($this->delta, 'VIEWER', 'merchant@delta.test');
        foreach (['CNA' => ['C&A Buying', 'C&A'], 'NXT' => ['Next Retail', 'Next']] as $code => [$name, $short]) {
            Buyer::query()->create(['company_id' => $this->delta->id, 'code' => $code, 'name' => $name, 'short_name' => $short, 'pi_address' => 'EU', 'registered_from' => '2026-01-01', 'active' => true]);
        }
        BuyerUserPermission::query()->create(['company_id' => $this->delta->id, 'kind' => 'MERCHANDISING', 'user_id' => $this->merchant->id, 'buyer_id' => $this->buyer('NXT')]);
    }

    public function test_a_contracts_jobs_come_from_order_summary_and_a_saved_budget_is_numbered_and_open(): void
    {
        $a = $this->order('26NCL00298', ['NCL/C&A/028/AUG/26'], 30000, 51300);
        $this->order('26NCL00299', ['NCL/C&A/028/AUG/26', 'NCL/C&A/030/MAR/26'], 22000, 40700);
        $this->order('26NCL00300', ['NCL/C&A/099/DEC/26'], 1000, 2000);
        $this->order('26NCL00301', ['NCL/C&A/028/AUG/26'], 500, 900, ['order_type' => 'DROPPED']);

        $contracts = collect($this->api($this->owner)->getJson('/api/v1/post-budget/contracts')->assertOk()->json('data.contracts'))->keyBy('contract_no');
        $this->assertSame(2, $contracts['NCL/C&A/028/AUG/26']['orders']); // the dropped order is left out
        $this->assertSame('C&A', $contracts['NCL/C&A/028/AUG/26']['buyer']);

        $jobs = $this->api($this->owner)->getJson('/api/v1/post-budget/contracts/jobs?contract='.urlencode('ncl/c&a/028/aug/26'))->assertOk()->json('data.jobs');
        $this->assertSame(['26NCL00298', '26NCL00299'], array_column($jobs, 'job_no'));
        $this->assertSame(30000.0, (float) $jobs[0]['qty']);

        $res = $this->api($this->owner)->postJson('/api/v1/post-budget/budgets', [
            'contract_no' => 'NCL/C&A/028/AUG/26', 'budget_date' => '2026-12-01', 'remarks' => 'Lot 1',
            'jobs' => [
                ['os_order_id' => $a->id, 'job_no' => 'ignored', 'style' => 'LATS0121', 'qty' => 30000, 'fob_value' => 51300, 'heads' => ['YARN' => 20000, 'KNIT' => 800, 'DYE' => '3500', 'CM' => 9000]],
                ['job_no' => 'MANUAL-1', 'style' => 'Extra', 'qty' => 100, 'fob_value' => 200, 'heads' => ['EMB' => 15.5]],
            ],
        ])->assertCreated();
        $no = $res->json('data.budget_no');
        $this->assertMatchesRegularExpression('/^PSB-CNA-\d{4}-M0001$/', $no); // typed by hand: its own M series (user, 2026-12-07)

        $b = $this->api($this->owner)->getJson('/api/v1/post-budget/budgets/'.urlencode($no))->assertOk()->json('data');
        $this->assertSame('OPEN', $b['status']);
        $this->assertSame('C&A', $b['buyer']);
        $this->assertSame('26NCL00298', $b['jobs'][0]['job_no']); // the order's own Job No, not what was sent
        $this->assertSame(['YARN', 'KNIT', 'DYE', 'CM'], $b['jobs'][0]['typed']);
        $this->assertEqualsWithDelta(33315.5, $b['totals']['total_cost'], 0.001); // 20000 + 800 + 3500 + 15.5 + CM 9000 (both jobs; CM in it, user 2026-12-07)
        $this->assertEqualsWithDelta(9000.0, $b['totals']['CM'], 0.001);
        // MATCHED: the Total Cost 33315.5 of a 51500 Value — not fully shared out, saved all the same (user, 2026-12-06).
        $this->assertFalse($b['totals']['matched']);
        $this->assertEqualsWithDelta(51500 - 33315.5, $b['totals']['gap'], 0.001);
        $this->assertEqualsWithDelta(33315.5 / 51500 * 100, $b['totals']['matched_pct'], 0.001);
        $this->assertSame(5, PsbBudgetLine::query()->count());
        $this->assertTrue(PsbChange::query()->where('kind', 'CREATE')->where('column_key', '26NCL00298 YARN')->exists());

        // The job now shows as taken.
        $jobs = $this->api($this->owner)->getJson('/api/v1/post-budget/contracts/jobs?contract='.urlencode('NCL/C&A/028/AUG/26'))->json('data.jobs');
        $this->assertSame($no, $jobs[0]['in_budget']);
        $this->assertNull($jobs[1]['in_budget']);
    }

    public function test_a_job_sits_in_one_open_budget_at_a_time(): void
    {
        $a = $this->order('26NCL00298', ['NCL/C&A/028/AUG/26'], 30000, 51300);
        $body = ['contract_no' => 'NCL/C&A/028/AUG/26', 'budget_date' => '2026-12-01', 'jobs' => [['os_order_id' => $a->id, 'job_no' => '26NCL00298', 'qty' => 1, 'fob_value' => 1]]];
        $this->api($this->owner)->postJson('/api/v1/post-budget/budgets', $body)->assertCreated();
        $this->api($this->owner)->postJson('/api/v1/post-budget/budgets', $body)->assertUnprocessable()->assertJsonValidationErrors('jobs.0.job_no');
        // Typed by hand with the same number (another case) is refused too.
        $this->api($this->owner)->postJson('/api/v1/post-budget/budgets', ['contract_no' => 'X', 'buyer_id' => $this->buyer('CNA'), 'budget_date' => '2026-12-01', 'jobs' => [['job_no' => '26ncl00298']]])
            ->assertUnprocessable()->assertJsonValidationErrors('jobs.0.job_no');
        // The same job on two rows of one budget: one job of both styles, added up (user, 2026-12-07 — one job holds several styles).
        $no = $this->api($this->owner)->postJson('/api/v1/post-budget/budgets', ['contract_no' => 'X', 'buyer_id' => $this->buyer('CNA'), 'budget_date' => '2026-12-01',
            'jobs' => [['job_no' => 'A1', 'style' => 'S1', 'qty' => 10, 'heads' => ['CM' => 5]], ['job_no' => 'a1', 'style' => 'S2', 'qty' => 20, 'heads' => ['CM' => 7]]]])->assertCreated()->json('data.budget_no');
        $job = $this->api($this->owner)->getJson('/api/v1/post-budget/budgets/'.urlencode($no))->json('data.jobs');
        $this->assertCount(1, $job);
        $this->assertSame(['A1', ['S1', 'S2'], 30.0], [$job[0]['job_no'], $job[0]['styles'], (float) $job[0]['qty']]);
        $this->assertEqualsWithDelta(12, $job[0]['heads']['CM'], 0.001);
    }

    public function test_edits_change_the_lines_and_are_logged_and_an_old_version_is_refused(): void
    {
        $no = $this->api($this->owner)->postJson('/api/v1/post-budget/budgets', [
            'contract_no' => 'NCL/TBH/031/SEP/26', 'buyer_id' => $this->buyer('CNA'), 'budget_date' => '2026-12-01',
            'jobs' => [['job_no' => 'J1', 'qty' => 100, 'fob_value' => 500, 'heads' => ['YARN' => 100, 'CM' => 50]], ['job_no' => 'J2', 'qty' => 10, 'fob_value' => 50]],
        ])->assertCreated()->json('data.budget_no');
        $b = PsbBudget::query()->firstOrFail();

        $this->api($this->owner)->patchJson('/api/v1/post-budget/budgets/'.urlencode($no), [
            'version' => 1, 'contract_no' => 'NCL/TBH/031/SEP/26', 'budget_date' => '2026-12-02',
            'jobs' => [['job_no' => 'J1', 'qty' => 100, 'fob_value' => 500, 'heads' => ['YARN' => 120, 'CM' => null, 'AOP' => 7]], ['job_no' => 'J3', 'qty' => 5, 'fob_value' => 25]],
        ])->assertOk()->assertJsonPath('data.version', 2);

        $lines = PsbBudgetLine::query()->get()->mapWithKeys(fn ($l) => [$l->head => $l->usd])->all();
        $this->assertEquals(['YARN' => 120.0, 'AOP' => 7.0], $lines);
        $log = PsbChange::query()->where('subject_id', $b->id)->where('kind', 'EDIT')->pluck('new_value', 'column_key')->all();
        $this->assertSame('120', $log['J1 YARN']);
        $this->assertNull($log['J1 CM']);
        $this->assertSame('2026-12-02', $log['budget_date']);
        $this->assertArrayHasKey('J2', $log); // removed
        $this->assertArrayHasKey('J3', $log); // added
        $this->assertNotEmpty($this->api($this->owner)->getJson('/api/v1/post-budget/budgets/'.urlencode($no).'/history')->assertOk()->json('data'));

        $this->api($this->owner)->patchJson('/api/v1/post-budget/budgets/'.urlencode($no), ['version' => 1, 'contract_no' => 'X', 'budget_date' => '2026-12-02', 'jobs' => [['job_no' => 'J1']]])->assertStatus(409);
    }

    public function test_a_merchandiser_reaches_only_their_teams_buyers(): void
    {
        $cna = $this->order('26NCL00298', ['NCL/C&A/028/AUG/26'], 100, 100);
        $next = $this->order('26NCL00400', ['NCL/NXT/001/JAN/27'], 100, 100, ['buyer' => 'Next'], 'NXT');

        $contracts = array_column($this->api($this->merchant)->getJson('/api/v1/post-budget/contracts')->assertOk()->json('data.contracts'), 'contract_no');
        $this->assertSame(['NCL/NXT/001/JAN/27'], $contracts);

        // Another buyer's order cannot be budgeted, nor a typed budget for that buyer.
        $this->api($this->merchant)->postJson('/api/v1/post-budget/budgets', ['contract_no' => 'NCL/C&A/028/AUG/26', 'budget_date' => '2026-12-01', 'jobs' => [['os_order_id' => $cna->id, 'job_no' => '26NCL00298']]])
            ->assertUnprocessable()->assertJsonValidationErrors('jobs.0.os_order_id');
        $this->api($this->merchant)->postJson('/api/v1/post-budget/budgets', ['contract_no' => 'X', 'buyer_id' => $this->buyer('CNA'), 'budget_date' => '2026-12-01', 'jobs' => [['job_no' => 'Z1']]])
            ->assertUnprocessable()->assertJsonValidationErrors('buyer_id');

        $mine = $this->api($this->merchant)->postJson('/api/v1/post-budget/budgets', ['contract_no' => 'NCL/NXT/001/JAN/27', 'budget_date' => '2026-12-01', 'jobs' => [['os_order_id' => $next->id, 'job_no' => '26NCL00400']]])
            ->assertCreated()->json('data.budget_no');
        $theirs = $this->api($this->owner)->postJson('/api/v1/post-budget/budgets', ['contract_no' => 'NCL/C&A/028/AUG/26', 'budget_date' => '2026-12-01', 'jobs' => [['os_order_id' => $cna->id, 'job_no' => '26NCL00298']]])
            ->assertCreated()->json('data.budget_no');
        $this->assertSame([$mine], array_column($this->api($this->merchant)->getJson('/api/v1/post-budget/budgets')->json('data'), 'budget_no'));
        $this->api($this->merchant)->getJson('/api/v1/post-budget/budgets/'.urlencode($theirs))->assertNotFound();
        // No delete grant.
        $this->api($this->merchant)->deleteJson('/api/v1/post-budget/budgets/'.urlencode($mine))->assertForbidden();
    }

    public function test_a_typed_contract_needs_a_buyer_and_a_deleted_budget_frees_its_jobs(): void
    {
        $this->api($this->owner)->postJson('/api/v1/post-budget/budgets', ['contract_no' => 'NOT-IN-OS', 'budget_date' => '2026-12-01', 'jobs' => [['job_no' => 'J9']]])
            ->assertUnprocessable()->assertJsonValidationErrors('buyer_id');
        $no = $this->api($this->owner)->postJson('/api/v1/post-budget/budgets', ['contract_no' => 'NOT-IN-OS', 'buyer_id' => $this->buyer('NXT'), 'budget_date' => '2026-12-01', 'jobs' => [['job_no' => 'J9', 'heads' => ['WOVEN' => '1250.5']]]])
            ->assertCreated()->json('data.budget_no');
        $this->assertStringStartsWith('PSB-NXT-', $no);

        $this->api($this->owner)->deleteJson('/api/v1/post-budget/budgets/'.urlencode($no))->assertOk();
        $this->assertSoftDeleted('psb_budgets', ['budget_no' => $no]);
        $this->assertTrue(PsbChange::query()->where('kind', 'DELETE')->exists());
        // J9 is free again; the next budget takes the next number.
        $next = $this->api($this->owner)->postJson('/api/v1/post-budget/budgets', ['contract_no' => 'NOT-IN-OS', 'buyer_id' => $this->buyer('NXT'), 'budget_date' => '2026-12-01', 'jobs' => [['job_no' => 'J9']]])
            ->assertCreated()->json('data.budget_no');
        $this->assertStringEndsWith('-M0002', $next); // typed by hand: the M series
    }

    private function buyer(string $code): string
    {
        return Buyer::query()->where('code', $code)->value('id');
    }

    /** @param  list<string>  $contracts */
    private function order(string $job, array $contracts, float $qty, float $value, array $over = [], string $buyer = 'CNA'): OsOrder
    {
        return OsOrder::query()->create([
            'serial_no' => ++$this->ssl, 'buyer_id' => $this->buyer($buyer), 'version' => 1,
            'values' => array_merge(['factory' => 'NCL', 'buyer' => 'C&A', 'style_number_name' => ["STYLE-{$job}"], 'job_no' => [$job], 'commercial_contract_number' => $contracts,
                'order_type' => 'Confirmed PO', 'quantity_pcs' => $qty, 'fob_value' => $value], $over),
        ]);
    }

    private function api(User $user): static
    {
        $this->flushHeaders();
        ['plain' => $plain] = app(IssueApiToken::class)->forUser($user, $this->delta->id, 'Test token');

        return $this->withToken($plain);
    }
}
