<?php

declare(strict_types=1);

namespace Tests\Feature\PostBudget;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\RoleBlueprint;
use App\Modules\Merchandise\Models\Buyer;
use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PostBudget\Models\PsbBudgetJob;
use App\Modules\PostBudget\Models\PsbBudgetLine;
use App\Modules\PostBudget\Models\PsbChange;
use App\Modules\Tenancy\Models\Company;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\TenantFixture;
use Tests\TestCase;

/**
 * A post-budget's accessories edited by hand (user, 2026-12-08): the cost
 * sheet import may need changing — change, add and delete lines, never below
 * what is issued; postbudget.accessories, given to the Merchandising Head
 * (not the merchandiser) for now; every change logged.
 */
class PostBudgetAccessoriesEditTest extends TestCase
{
    use RefreshDatabase;

    private Company $delta;

    private User $owner;

    public function test_lines_change_add_and_go_but_not_below_what_is_issued(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->delta = TenantFixture::company('Delta Apparels Ltd', 'DAL');
        TenantFixture::actingAsTenant($this->delta);
        $this->owner = TenantFixture::user($this->delta, 'COMPANY_OWNER', 'owner@delta.test');
        $buyer = Buyer::query()->create(['company_id' => $this->delta->id, 'code' => 'CNA', 'name' => 'C&A Buying', 'short_name' => 'C&A', 'pi_address' => 'EU', 'registered_from' => '2026-01-01', 'active' => true]);
        $no = $this->api()->postJson('/api/v1/post-budget/budgets', ['contract_no' => 'NCL/C&A/090', 'buyer_id' => $buyer->id, 'budget_date' => '2026-12-01',
            'jobs' => [['job_no' => 'J1', 'qty' => 100, 'fob_value' => 500, 'heads' => ['CM' => 50]], ['job_no' => 'J2', 'qty' => 50, 'fob_value' => 250]]])->assertCreated()->json('data.budget_no');
        $b = PsbBudget::query()->sole();
        $j1 = PsbBudgetJob::query()->where('job_no', 'J1')->value('id');
        $care = PsbBudgetLine::query()->create(['budget_id' => $b->id, 'budget_job_id' => $j1, 'head' => 'ACC', 'item_name' => 'Care Label', 'usd' => 40, 'info' => ['unit' => 'PCS', 'rate' => 0.02]]);
        $poly = PsbBudgetLine::query()->create(['budget_id' => $b->id, 'budget_job_id' => $j1, 'head' => 'ACC', 'item_name' => 'Poly', 'usd' => 10]);
        // 25 of the Care Label issued.
        $this->api()->postJson('/api/v1/post-budget/issues', ['contract_no' => 'NCL/C&A/090', 'issue_date' => '2026-12-05', 'lines' => [['line_id' => $care->id, 'usd' => 25]]])->assertCreated();

        $show = $this->api()->getJson('/api/v1/post-budget/budgets/'.urlencode($no))->assertOk()->json('data');
        $this->assertTrue($show['can_edit_acc']);
        $this->api()->getJson('/api/v1/post-budget/accessory-options')->assertOk()->assertJsonStructure(['data' => ['items', 'suppliers']]);
        $line = fn (array $over) => array_merge(['id' => null, 'job_no' => 'J1', 'item' => 'X', 'usd' => 1], $over);

        // Below what is issued: refused; deleting an issued line: refused.
        $this->api()->putJson('/api/v1/post-budget/budgets/'.urlencode($no).'/accessories', ['version' => $show['version'], 'lines' => [$line(['id' => $care->id, 'item' => 'Care Label', 'usd' => 20]), $line(['id' => $poly->id, 'item' => 'Poly', 'usd' => 10])]])
            ->assertUnprocessable()->assertJsonValidationErrors('lines.0.usd');
        $this->api()->putJson('/api/v1/post-budget/budgets/'.urlencode($no).'/accessories', ['version' => $show['version'], 'lines' => [$line(['id' => $poly->id, 'item' => 'Poly', 'usd' => 10])]])
            ->assertUnprocessable()->assertJsonValidationErrors('lines');

        // Care Label raised to 45 (rate and unit with it), Poly deleted, a Hangtag added on J2.
        $done = $this->api()->putJson('/api/v1/post-budget/budgets/'.urlencode($no).'/accessories', ['version' => $show['version'], 'lines' => [
            $line(['id' => $care->id, 'item' => 'Care Label', 'usd' => 45, 'rate' => 0.03, 'unit' => 'PCS', 'remarks' => 'Price up']),
            $line(['job_no' => 'J2', 'item' => 'Hangtag', 'usd' => 12.5, 'nominated' => 'Nominated']),
        ]])->assertOk()->json('data');
        $this->assertSame($show['version'] + 1, $done['version']);
        $acc = PsbBudgetLine::query()->where('head', 'ACC')->orderBy('item_name')->get();
        $this->assertSame(['Care Label', 'Hangtag'], $acc->pluck('item_name')->all());
        $this->assertEqualsWithDelta(45, $acc[0]->usd, 0.001);
        $this->assertSame(['PCS', 0.03, 'Price up'], [$acc[0]->info['unit'], $acc[0]->info['rate'], $acc[0]->info['remarks']]);
        $this->assertSame('Nominated', $acc[1]->info['nominated']);
        $this->assertNull(PsbBudgetLine::query()->find($poly->id));
        $this->assertSame(3, PsbChange::query()->where('kind', 'ACC_EDIT')->count()); // raised, added, deleted
        $this->assertEqualsWithDelta(57.5, $this->api()->getJson('/api/v1/post-budget/budgets/'.urlencode($no))->json('data.totals.ACC'), 0.001);
        // An old version is refused.
        $this->api()->putJson('/api/v1/post-budget/budgets/'.urlencode($no).'/accessories', ['version' => $show['version'], 'lines' => []])->assertStatus(409);
    }

    public function test_the_merchandising_head_edits_accessories_the_merchandiser_does_not_yet(): void
    {
        $all = ['postbudget.view', 'postbudget.update', 'postbudget.accessories', 'postbudget.close'];
        $merch = RoleBlueprint::departments();
        $patterns = collect($merch)->firstWhere(fn ($r) => in_array('postbudget.accessories', $r[4] ?? [], true))[4] ?? [];
        $this->assertNotSame([], $patterns);
        $this->assertContains('postbudget.accessories', RoleBlueprint::expand($patterns, 'HEAD', $all));
        $this->assertNotContains('postbudget.accessories', RoleBlueprint::expand($patterns, 'EXECUTIVE', $all));
        $this->assertContains('postbudget.update', RoleBlueprint::expand($patterns, 'EXECUTIVE', $all));
    }

    private function api(): static
    {
        $this->flushHeaders();

        return $this->withToken(app(IssueApiToken::class)->forUser($this->owner, $this->delta->id, 'Test token')['plain']);
    }
}
