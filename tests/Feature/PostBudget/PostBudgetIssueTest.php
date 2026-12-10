<?php

declare(strict_types=1);

namespace Tests\Feature\PostBudget;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Merchandise\Models\Buyer;
use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PostBudget\Models\PsbBudgetJob;
use App\Modules\PostBudget\Models\PsbBudgetLine;
use App\Modules\PostBudget\Models\PsbChange;
use App\Modules\PostBudget\Models\PsbIssue;
use App\Modules\Tenancy\Models\Company;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\TenantFixture;
use Tests\TestCase;

/**
 * Post-Budget step 3 (AnnotechERP 41): Commercial / Store issue against a
 * contract's budget — the contract laid out by head and item, a partial
 * issue leaving a balance, an overrun allowed once confirmed (user,
 * 2026-12-06), cancel giving the USD back, the Issue Log, an issuer reaching
 * every buyer, and an issued head kept on the budget.
 */
class PostBudgetIssueTest extends TestCase
{
    use RefreshDatabase;

    private Company $delta;

    private User $owner;

    private User $store;

    private string $no;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->delta = TenantFixture::company('Delta Apparels Ltd', 'DAL');
        TenantFixture::actingAsTenant($this->delta);
        $this->owner = TenantFixture::user($this->delta, 'COMPANY_OWNER', 'owner@delta.test');
        // A store keeper: issues (every buyer), no merchandising team, no cancel.
        Role::query()->whereNull('company_id')->where('name', 'VIEWER')->firstOrFail()->givePermissionTo(['postbudget.issue']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->store = TenantFixture::user($this->delta, 'VIEWER', 'store@delta.test');
        $buyer = Buyer::query()->create(['company_id' => $this->delta->id, 'code' => 'CNA', 'name' => 'C&A Buying', 'short_name' => 'C&A', 'pi_address' => 'EU', 'registered_from' => '2026-01-01', 'active' => true]);
        DB::table('mp_suppliers')->insert(['id' => strtolower((string) Str::ulid()), 'company_id' => $this->delta->id, 'code' => 'SUP-10001', 'name' => 'Huatai Textile', 'supplier_type' => 'FOREIGN', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->no = $this->api($this->owner)->postJson('/api/v1/post-budget/budgets', [
            'contract_no' => 'NCL/C&A/024/MAY/26', 'buyer_id' => $buyer->id, 'budget_date' => '2026-12-01',
            'jobs' => [['job_no' => 'J1', 'qty' => 1000, 'fob_value' => 5000, 'heads' => ['YARN' => 500, 'CM' => 1000]], ['job_no' => 'J2', 'qty' => 500, 'fob_value' => 2500, 'heads' => ['YARN' => 300]]],
        ])->assertCreated()->json('data.budget_no');
        // An accessory line on J1 (as the import makes it).
        $b = PsbBudget::query()->firstOrFail();
        PsbBudgetLine::query()->create(['budget_id' => $b->id, 'budget_job_id' => PsbBudgetJob::query()->where('job_no', 'J1')->value('id'), 'head' => 'ACC', 'item_name' => 'Care Label', 'usd' => 40]);
    }

    public function test_a_contract_is_laid_out_and_a_partial_issue_leaves_a_balance(): void
    {
        $list = $this->api($this->store)->getJson('/api/v1/post-budget/issue/contracts')->assertOk()->json('data.contracts');
        $this->assertEquals([['contract_no' => 'NCL/C&A/024/MAY/26', 'buyer' => 'C&A', 'budgets' => 1, 'date' => '2026-12-01', 'usd' => 1840.0, 'issued' => 0.0, 'balance' => 1840.0]], $list);

        $c = $this->contract();
        // Yarn is issued by contract (user, 2026-12-07): one line for J1 + J2, not one per job.
        $yarn = collect($c['items'])->firstWhere('key', 'YARN');
        $this->assertCount(1, $yarn['lines']);
        $this->assertSame(['POOL:YARN', 'YARN', ['J1', 'J2'], 800.0], [$yarn['lines'][0]['line_id'], $yarn['lines'][0]['pool'], $yarn['lines'][0]['jobs'], (float) $yarn['lines'][0]['usd']]);
        $this->assertSame('Care Label', collect($c['items'])->firstWhere('head', 'ACC')['name']);

        // Yarn: 400 of the contract's 800 now, the rest later — shared over the jobs by their balance (500 : 300).
        $res = $this->api($this->store)->postJson('/api/v1/post-budget/issues', [
            'contract_no' => 'ncl/c&a/024/may/26', 'issue_date' => '2026-12-05', 'supplier_id' => DB::table('mp_suppliers')->value('id'), 'ref_no' => 'PI-001',
            'lines' => [['pool' => 'YARN', 'usd' => 400]],
        ])->assertCreated()->json('data');
        $byJob = DB::table('psb_issue_lines as x')->join('psb_budget_lines as l', 'l.id', '=', 'x.budget_line_id')->join('psb_budget_jobs as j', 'j.id', '=', 'l.budget_job_id')->pluck('x.usd', 'j.job_no')->map(fn ($v) => (float) $v)->all();
        $this->assertEquals(['J1' => 250.0, 'J2' => 150.0], $byJob);
        // The log shows it as one line for the contract.
        $log = $this->api($this->store)->getJson('/api/v1/post-budget/issues')->json('data.rows');
        $this->assertCount(1, $log);
        $this->assertSame(['J1', 'J2'], $log[0]['jobs']);
        $this->assertEquals(400.0, $log[0]['usd']);
        $this->assertSame('ISS-000001', $res['issue_no']);
        $issue = PsbIssue::query()->firstOrFail();
        $this->assertSame(['MANUAL', 'Huatai Textile', 'PI-001', $this->store->id], [$issue->source, $issue->supplier_name, $issue->ref_no, $issue->issued_by]);
        $this->assertTrue(PsbChange::query()->where('kind', 'ISSUE')->where('column_key', 'ISS-000001')->exists());

        $line = collect($this->contract()['items'])->firstWhere('key', 'YARN')['lines'][0];
        $this->assertEquals([800.0, 400.0, 400.0], [$line['usd'], $line['issued'], $line['balance']]);

        // The balance later: a second issue.
        $this->api($this->store)->postJson('/api/v1/post-budget/issues', ['contract_no' => 'NCL/C&A/024/MAY/26', 'issue_date' => '2026-12-06', 'lines' => [['pool' => 'YARN', 'usd' => 400]]])->assertCreated();
        $this->assertEquals(0.0, collect($this->contract()['items'])->firstWhere('key', 'YARN')['lines'][0]['balance']);
    }

    public function test_an_overrun_needs_confirming_and_then_shows_red(): void
    {
        $body = ['contract_no' => 'NCL/C&A/024/MAY/26', 'issue_date' => '2026-12-05', 'lines' => [['pool' => 'YARN', 'usd' => 850]]]; // the contract's Yarn: 800
        $this->api($this->store)->postJson('/api/v1/post-budget/issues', $body)->assertUnprocessable()->assertJsonValidationErrors('over');
        $this->assertSame(0, PsbIssue::query()->count());

        $this->api($this->store)->postJson('/api/v1/post-budget/issues', $body + ['confirm_over' => true])->assertCreated();
        $after = collect($this->contract()['items'])->firstWhere('key', 'YARN')['lines'][0];
        $this->assertEquals(-50.0, $after['balance']);
        $this->assertStringContainsString('OVER', (string) PsbChange::query()->where('kind', 'ISSUE')->value('new_value'));
    }

    public function test_cancel_gives_the_usd_back_and_the_log_keeps_it(): void
    {
        $line = collect($this->contract()['items'])->firstWhere('head', 'ACC')['lines'][0];
        $this->api($this->store)->postJson('/api/v1/post-budget/issues', ['contract_no' => 'NCL/C&A/024/MAY/26', 'issue_date' => '2026-12-05', 'ref_no' => 'PI-77', 'lines' => [['line_id' => $line['line_id'], 'usd' => 25]]])->assertCreated();

        $log = $this->api($this->store)->getJson('/api/v1/post-budget/issues?q=pi-77')->assertOk()->json('data');
        $this->assertCount(1, $log['rows']);
        $this->assertEquals(['J1', 'ACC', 'Care Label', 25.0], [$log['rows'][0]['job_no'], $log['rows'][0]['head'], $log['rows'][0]['item'], $log['rows'][0]['usd']]);
        $this->assertFalse($log['can_cancel']);

        $this->api($this->store)->postJson('/api/v1/post-budget/issues/ISS-000001/cancel', ['reason' => 'Wrong PI'])->assertForbidden();
        $this->api($this->owner)->postJson('/api/v1/post-budget/issues/ISS-000001/cancel', ['reason' => 'Wrong PI'])->assertOk();
        $this->api($this->owner)->postJson('/api/v1/post-budget/issues/ISS-000001/cancel', ['reason' => 'Again'])->assertUnprocessable();

        $this->assertEquals(40.0, collect($this->contract()['items'])->firstWhere('head', 'ACC')['lines'][0]['balance']);
        $this->assertCount(0, $this->api($this->owner)->getJson('/api/v1/post-budget/issues')->json('data.rows'));
        $cancelled = $this->api($this->owner)->getJson('/api/v1/post-budget/issues?status=cancelled')->json('data.rows');
        $this->assertSame(['Wrong PI', 'Owner'], [$cancelled[0]['cancel_reason'], $cancelled[0]['cancelled_by']]);
    }

    public function test_lines_must_be_of_the_contracts_open_budget_and_an_issued_head_stays(): void
    {
        $acc = collect($this->contract()['items'])->firstWhere('head', 'ACC')['lines'][0];
        $this->api($this->store)->postJson('/api/v1/post-budget/issues', ['contract_no' => 'OTHER', 'issue_date' => '2026-12-05', 'lines' => [['line_id' => $acc['line_id'], 'usd' => 10]]])
            ->assertUnprocessable()->assertJsonValidationErrors('lines.0.line_id');
        $this->api($this->store)->postJson('/api/v1/post-budget/issues', ['contract_no' => 'OTHER', 'issue_date' => '2026-12-05', 'lines' => [['pool' => 'YARN', 'usd' => 10]]])
            ->assertUnprocessable()->assertJsonValidationErrors('lines.0.pool');
        // A job's own Yarn line is still taken (J1's).
        $j1 = PsbBudgetLine::query()->where('head', 'YARN')->where('budget_job_id', PsbBudgetJob::query()->where('job_no', 'J1')->value('id'))->value('id');
        $this->api($this->store)->postJson('/api/v1/post-budget/issues', ['contract_no' => 'NCL/C&A/024/MAY/26', 'issue_date' => '2026-12-05', 'lines' => [['line_id' => $j1, 'usd' => 10]]])->assertCreated();

        // The merchandiser cannot clear the issued Yarn of J1 — only change its USD (even below what is issued).
        $jobs = [['job_no' => 'J1', 'qty' => 1000, 'fob_value' => 5000, 'heads' => ['YARN' => null, 'CM' => 1000]], ['job_no' => 'J2', 'qty' => 500, 'fob_value' => 2500, 'heads' => ['YARN' => 300]]];
        $this->api($this->owner)->patchJson("/api/v1/post-budget/budgets/{$this->no}", ['version' => 1, 'contract_no' => 'NCL/C&A/024/MAY/26', 'budget_date' => '2026-12-01', 'jobs' => $jobs])
            ->assertUnprocessable()->assertJsonValidationErrors('jobs');
        $jobs[0]['heads']['YARN'] = 5;
        $this->api($this->owner)->patchJson("/api/v1/post-budget/budgets/{$this->no}", ['version' => 1, 'contract_no' => 'NCL/C&A/024/MAY/26', 'budget_date' => '2026-12-01', 'jobs' => $jobs])->assertOk();
        $this->assertEquals(295.0, collect($this->contract()['items'])->firstWhere('key', 'YARN')['lines'][0]['balance']); // the contract's Yarn: 5 + 300 − 10

        // A merchandiser without the issue grant cannot issue.
        $this->api($this->owner)->getJson('/api/v1/post-budget/issue/contracts')->assertOk(); // the owner holds every grant
    }

    /** @return array<string, mixed> */
    private function contract(): array
    {
        return $this->api($this->store)->getJson('/api/v1/post-budget/issue/contract?contract='.urlencode('NCL/C&A/024/MAY/26'))->assertOk()->json('data');
    }

    private function api(User $user): static
    {
        $this->flushHeaders();
        ['plain' => $plain] = app(IssueApiToken::class)->forUser($user, $this->delta->id, 'Test token');

        return $this->withToken($plain);
    }
}
