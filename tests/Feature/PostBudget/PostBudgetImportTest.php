<?php

declare(strict_types=1);

namespace Tests\Feature\PostBudget;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Merchandise\Models\Buyer;
use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PostBudget\Models\PsbBudgetLine;
use App\Modules\PostBudget\Models\PsbChange;
use App\Modules\PostBudget\Models\PsbImportMap;
use App\Modules\PostBudget\Models\PsbIssue;
use App\Modules\PostBudget\Models\PsbIssueLine;
use App\Modules\PreBudget\Models\PbAccessoryItem;
use App\Modules\Tenancy\Models\Company;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\TenantFixture;
use Tests\TestCase;

/**
 * Post-Budget step 2 (AnnotechERP 41): the accessories cost sheet into a
 * budget — columns matched by heading (the item from "Acessories Item", its
 * "Acc. Name" a detail), a job whose number is blank, a sum row with no label,
 * the PI columns as earlier issues, the
 * sheet's Grand Total checked, masters added, re-import replacing, a column
 * choice remembered, and the guards around issued lines.
 */
class PostBudgetImportTest extends TestCase
{
    use RefreshDatabase;

    private Company $delta;

    private User $owner;

    private string $no;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
        $this->delta = TenantFixture::company('Delta Apparels Ltd', 'DAL');
        TenantFixture::actingAsTenant($this->delta);
        $this->owner = TenantFixture::user($this->delta, 'COMPANY_OWNER', 'owner@delta.test');
        $buyer = Buyer::query()->create(['company_id' => $this->delta->id, 'code' => 'TBH', 'name' => 'TBH Global', 'short_name' => 'TBH', 'pi_address' => 'EU', 'registered_from' => '2026-01-01', 'active' => true]);
        PbAccessoryItem::query()->create(['company_id' => $this->delta->id, 'code' => 'ACC-0001', 'name' => 'Sewing Thread', 'active' => true]);
        DB::table('mp_suppliers')->insert(['id' => strtolower((string) Str::ulid()), 'company_id' => $this->delta->id, 'code' => 'SUP-10001', 'name' => 'NRG', 'supplier_type' => 'LOCAL_NON_EPZ', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->no = $this->api()->postJson('/api/v1/post-budget/budgets', [
            'contract_no' => 'NCL/TBH/028/AUG/26', 'buyer_id' => $buyer->id, 'budget_date' => '2026-12-01',
            'jobs' => [['job_no' => 'J1', 'style' => 'ST1', 'qty' => 1200, 'fob_value' => 2400, 'heads' => ['YARN' => 500]], ['job_no' => 'J2', 'style' => 'ST2', 'qty' => 600, 'fob_value' => 1200]],
        ])->assertCreated()->json('data.budget_no');
    }

    public function test_a_cost_sheet_is_read_previewed_and_imported_with_its_earlier_issues(): void
    {
        $up = $this->upload()->assertOk()->json('data');
        $this->assertSame([['name' => '52000', 'heading_row' => 4, 'rows' => 10], ['name' => 'Notes', 'heading_row' => null, 'rows' => 1]], $up['sheets']);

        $plan = $this->preview($up['token'])->assertOk()->json('data');
        $this->assertTrue($plan['totals']['value_ok']);
        $this->assertTrue($plan['totals']['purchase_ok']);
        $this->assertEqualsWithDelta(43.26, $plan['totals']['file_value'], 0.001);
        $this->assertSame(['NCL-26087', 'PI-55'], $plan['file']['pi']);
        [$j1, $blank] = $plan['jobs'];
        $this->assertSame('J1', $j1['target']);
        $this->assertSame('Sewing Thread', $j1['items'][0]['item']);
        $this->assertSame('21 Tex', $j1['items'][0]['detail']);
        $this->assertNull($blank['job_no']); // its number left blank on the sheet
        $this->assertSame('SKIP', $blank['target']);
        $this->assertFalse($blank['items'][0]['worked_out']); // the sheet has a Total Value column: its own value is taken
        $this->assertEqualsWithDelta(6.18, $blank['items'][0]['usd'], 0.0001);
        $this->assertEqualsCanonicalizing(['Care Label', 'Main Label'], $plan['new_items']);
        $this->assertEqualsCanonicalizing(['Alpha Ad', 'New Sup Co'], $plan['new_suppliers']);

        $res = $this->api()->postJson("/api/v1/post-budget/budgets/{$this->no}/import", [
            'token' => $up['token'], 'sheet' => '52000', 'assign' => [$blank['key'] => 'J2'], 'version' => 1,
            'options' => ['create_items' => true, 'create_suppliers' => true, 'issues' => true],
        ])->assertOk()->json('data');
        $this->assertSame(3, $res['lines']);
        $this->assertEqualsWithDelta(43.26, $res['usd'], 0.001);
        $this->assertSame(2, $res['issues']);
        $this->assertEqualsWithDelta(18.0, $res['issued'], 0.001);

        $this->assertSame(3, PsbBudgetLine::query()->where('head', 'ACC')->count());
        $this->assertSame(3, PbAccessoryItem::query()->count());
        $this->assertSame(3, DB::table('mp_suppliers')->count());
        $pi = PsbIssue::query()->where('ref_no', 'NCL-26087')->firstOrFail();
        $this->assertSame('IMPORT', $pi->source);
        $this->assertEqualsWithDelta(13.0, (float) $pi->lines()->sum('usd'), 0.001); // J1's thread 10 + J2's label 3
        $this->assertTrue(PsbChange::query()->where('kind', 'IMPORT')->where('column_key', 'acc_lines')->where('new_value', '3')->exists());

        $b = $this->api()->getJson("/api/v1/post-budget/budgets/{$this->no}")->assertOk()->json('data');
        $this->assertSame(2, $b['version']);
        $this->assertEqualsWithDelta(43.26, $b['totals']['ACC'], 0.001);
        $this->assertEqualsWithDelta(18.0, $b['totals']['issued'], 0.001);
        $thread = $b['accessories'][0]['lines'][0];
        $this->assertEquals(['Sewing Thread', 'NRG', 24.72, 10.0, 14.72], [$thread['item'], $thread['supplier'], $thread['usd'], $thread['issued'], $thread['balance']]);

        // Again: the jobs' accessories and their imported issues are replaced, not doubled.
        $this->api()->postJson("/api/v1/post-budget/budgets/{$this->no}/import", [
            'token' => $up['token'], 'sheet' => '52000', 'assign' => [$blank['key'] => 'J2'], 'version' => 2, 'options' => ['issues' => true],
        ])->assertOk();
        $this->assertSame(3, PsbBudgetLine::query()->where('head', 'ACC')->count());
        $this->assertSame(2, PsbIssue::query()->count());
        $this->assertEqualsWithDelta(18.0, (float) PsbIssueLine::query()->sum('usd'), 0.001);
        $this->assertSame(1, PsbBudgetLine::query()->where('head', 'YARN')->count()); // the typed heads stay
    }

    public function test_a_new_job_is_added_a_taken_one_refused_and_a_column_choice_is_remembered(): void
    {
        $up = $this->upload(['J7'])->json('data');
        $plan = $this->preview($up['token'])->json('data');
        $this->assertSame('NEW', $plan['jobs'][0]['target']); // J7 is not in the budget

        // The user reads Unit as Remarks: remembered for the company.
        $plan = $this->preview($up['token'], ['O' => 'remarks'])->json('data');
        $this->assertSame('remarks', collect($plan['file']['headings'])->firstWhere('col', 'O')['field']);
        $this->api()->postJson("/api/v1/post-budget/budgets/{$this->no}/import", ['token' => $up['token'], 'sheet' => '52000', 'map' => ['O' => 'remarks'], 'version' => 1, 'options' => []])->assertOk();
        $this->assertSame('remarks', PsbImportMap::query()->where('heading', 'unit')->value('field'));
        $this->assertTrue(PsbBudget::query()->firstOrFail()->jobs()->where('job_no', 'J7')->exists());
        $this->assertSame(0, PsbIssue::query()->count()); // earlier issues not asked for

        $again = $this->preview($this->upload(['J7'])->json('data.token'))->json('data');
        $this->assertSame('remarks', collect($again['file']['headings'])->firstWhere('col', 'O')['field']);

        // A job in another open budget cannot come in as new.
        $this->api()->postJson('/api/v1/post-budget/budgets', ['contract_no' => 'OTHER', 'buyer_id' => Buyer::query()->value('id'), 'budget_date' => '2026-12-01', 'jobs' => [['job_no' => 'J8']]])->assertCreated();
        $plan = $this->preview($this->upload(['J8'])->json('data.token'))->json('data');
        $this->assertSame('SKIP', $plan['jobs'][0]['target']);
        $this->assertNotNull($plan['jobs'][0]['taken_in']);
    }

    public function test_issued_lines_guard_the_job_and_the_budget(): void
    {
        $token = $this->upload()->json('data.token');
        $this->api()->postJson("/api/v1/post-budget/budgets/{$this->no}/import", ['token' => $token, 'sheet' => '52000', 'version' => 1, 'options' => ['issues' => true]])->assertOk();

        // Imported issues on J1: the budget cannot be deleted, J1 cannot be taken out.
        $this->api()->deleteJson("/api/v1/post-budget/budgets/{$this->no}")->assertUnprocessable()->assertJsonValidationErrors('budget');
        $this->api()->patchJson("/api/v1/post-budget/budgets/{$this->no}", ['version' => 2, 'contract_no' => 'NCL/TBH/028/AUG/26', 'budget_date' => '2026-12-01', 'jobs' => [['job_no' => 'J2']]])
            ->assertUnprocessable()->assertJsonValidationErrors('jobs');

        // An issue made in the app on J1's accessories: its lines are never replaced by an import.
        $line = PsbBudgetLine::query()->where('head', 'ACC')->firstOrFail();
        $issue = PsbIssue::query()->create(['issue_no' => 'ISS-999999', 'issue_seq' => 999999, 'contract_no' => 'NCL/TBH/028/AUG/26', 'issue_date' => '2026-12-05', 'source' => 'MANUAL']);
        PsbIssueLine::query()->create(['issue_id' => $issue->id, 'budget_line_id' => $line->id, 'usd' => 1]);
        $plan = $this->preview($token)->json('data');
        $this->assertSame('issued', $plan['jobs'][0]['blocked']);
        $this->api()->postJson("/api/v1/post-budget/budgets/{$this->no}/import", ['token' => $token, 'sheet' => '52000', 'version' => 2, 'options' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('assign');
    }

    public function test_an_old_style_job_number_on_the_sheet_finds_its_budget_job(): void
    {
        // The budget holds 26NCL00040 (Job No as written now); the old sheet says "NCL-26 -00040".
        $b = PsbBudget::query()->firstOrFail();
        $this->api()->patchJson("/api/v1/post-budget/budgets/{$this->no}", ['version' => 1, 'contract_no' => $b->contract_no, 'budget_date' => '2026-12-01', 'jobs' => [['job_no' => '26NCL00040']]])->assertOk();
        $plan = $this->preview($this->upload(['NCL-26 -00040'])->json('data.token'))->json('data');
        $this->assertSame('26NCL00040', $plan['jobs'][0]['target']);
        $this->assertSame('NCL-26 -00040', $plan['jobs'][0]['sheet_job_no']);
    }

    public function test_only_an_xlsx_workbook_is_taken(): void
    {
        $this->api()->post('/api/v1/post-budget/import/upload', ['file' => UploadedFile::fake()->create('cost.csv', 2, 'text/csv')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->api()->postJson("/api/v1/post-budget/budgets/{$this->no}/import/preview", ['token' => str_repeat('a', 26), 'sheet' => '52000'])
            ->assertUnprocessable()->assertJsonValidationErrors('token');
    }

    public function test_several_sheets_at_once_a_job_left_out_and_accessories_deleted(): void
    {
        $up = $this->upload(['J1'], true)->json('data');
        $this->assertSame(['52000', '26000', 'Notes'], array_column($up['sheets'], 'name'));

        // Two sheets ticked: their jobs listed together, each with its sheet; the sheets' Grand Totals added up.
        $plan = $this->api()->postJson("/api/v1/post-budget/budgets/{$this->no}/import/preview", ['token' => $up['token'], 'sheets' => ['52000', '26000']])->assertOk()->json('data');
        $this->assertSame(['0:J1', '0:ROW8', '1:J2'], array_column($plan['jobs'], 'key'));
        $this->assertSame(['52000', '52000', '26000'], array_column($plan['jobs'], 'sheet'));
        $this->assertSame(['52000', '26000'], array_column($plan['files'], 'sheet'));
        $this->assertEqualsWithDelta(48.26, $plan['totals']['file_value'], 0.001);
        $this->assertTrue($plan['totals']['value_ok']);

        // The blank job into J2 as well: J2 is filled from both sheets — told on each.
        $plan = $this->api()->postJson("/api/v1/post-budget/budgets/{$this->no}/import/preview", ['token' => $up['token'], 'sheets' => ['52000', '26000'], 'assign' => ['0:ROW8' => 'J2']])->json('data');
        $this->assertSame(['26000'], $plan['jobs'][1]['also']);
        $this->assertSame(['52000'], $plan['jobs'][2]['also']);
        $this->assertSame([], $plan['jobs'][0]['also']);

        $res = $this->api()->postJson("/api/v1/post-budget/budgets/{$this->no}/import", [
            'token' => $up['token'], 'sheets' => ['52000', '26000'], 'assign' => ['0:ROW8' => 'J2'], 'version' => 1, 'options' => ['create_items' => true, 'issues' => true],
        ])->assertOk()->json('data');
        $this->assertSame(4, $res['lines']);
        $j2 = PsbBudgetLine::query()->where('head', 'ACC')->whereHas('job', fn ($q) => $q->where('job_no', 'J2'))->orderBy('sort_order')->get();
        $this->assertSame(['Main Label', 'Zipper'], $j2->pluck('item_name')->all()); // both sheets' lines kept, in order
        $this->assertSame(['52000', '26000'], $j2->map(fn ($l) => $l->info['sheet'])->all());
        $b = $this->api()->getJson("/api/v1/post-budget/budgets/{$this->no}")->json('data');
        $this->assertSame(['ST2'], $b['accessories'][1]['styles']);
        $this->assertSame(['52000', '26000'], $b['accessories'][1]['sheets']);
        $this->assertTrue($b['accessories'][1]['clearable']);

        // A job ticked out is left alone: J1 not re-imported, J2 replaced (not doubled).
        $this->api()->postJson("/api/v1/post-budget/budgets/{$this->no}/import", [
            'token' => $up['token'], 'sheets' => ['52000', '26000'], 'assign' => ['0:J1' => 'SKIP', '0:ROW8' => 'J2'], 'version' => 2, 'options' => ['issues' => true],
        ])->assertOk();
        $this->assertSame(4, PsbBudgetLine::query()->where('head', 'ACC')->count());

        // J1's accessories deleted, with the issues the import brought for them.
        $this->api()->deleteJson("/api/v1/post-budget/budgets/{$this->no}/accessories", ['version' => 3, 'job_no' => 'J1'])->assertOk()->assertJsonPath('data.lines', 2);
        $this->assertSame(['J2'], PsbBudgetLine::query()->where('head', 'ACC')->with('job')->get()->pluck('job.job_no')->unique()->values()->all());
        $this->assertFalse(PsbIssue::query()->where('ref_no', 'PI-55')->exists()); // only J1's care label was on PI-55
        $this->assertTrue(PsbChange::query()->where('kind', 'ACC_CLEAR')->exists());

        // An issue made here on J2: its lines are not deleted, alone or with all.
        $issue = PsbIssue::query()->create(['issue_no' => 'ISS-999999', 'issue_seq' => 999999, 'contract_no' => 'NCL/TBH/028/AUG/26', 'issue_date' => '2026-12-05', 'source' => 'MANUAL']);
        PsbIssueLine::query()->create(['issue_id' => $issue->id, 'budget_line_id' => PsbBudgetLine::query()->where('head', 'ACC')->value('id'), 'usd' => 1]);
        $this->api()->deleteJson("/api/v1/post-budget/budgets/{$this->no}/accessories", ['version' => 4, 'job_no' => 'J2'])->assertUnprocessable()->assertJsonValidationErrors('job_no');
        $this->api()->deleteJson("/api/v1/post-budget/budgets/{$this->no}/accessories", ['version' => 4])->assertUnprocessable()->assertJsonValidationErrors('job_no');
        $this->assertFalse($this->api()->getJson("/api/v1/post-budget/budgets/{$this->no}")->json('data.accessories.0.clearable'));
        $this->assertSame(2, PsbBudgetLine::query()->where('head', 'ACC')->count());
    }

    /** A Norban-style lot sheet: row 4 headings; the second job's number blank; a sum row with no label; two PI columns. @param  list<string>  $jobs */
    private function upload(array $jobs = ['J1'], bool $second = false): \Illuminate\Testing\TestResponse
    {
        $book = new Spreadsheet;
        $ws = $book->getActiveSheet()->setTitle('52000');
        $ws->setCellValue('A1', 'Norban Comtex Ltd.');
        $heads = ['SL No.', 'JOB List', 'Style no.', 'Order Quantity', 'Order qty with (+3 %)', ' Price', ' Value', 'Acessories Item', 'Acc. Name', 'Supplier', 'Buyer Nominated/ Non Nominated',
            'Cost per pc Garment', 'Cost per DOZ Garments', 'Rate for Accessories item', 'Unit', 'Total Value', 'NCL-26087', 'PI-55', 'Total Purchase', 'Diff.- USD'];
        $ws->fromArray(['SL No.', 'JOB List', 'Style no.', 'Order Quantity', 'Order qty with (+3 %)', ' Price', ' Value', 'Acessories Item', 'Acc. Name', 'Supplier', 'Buyer Nominated/ Non Nominated',
            'Cost per pc Garment', 'Cost per DOZ Garments', 'Rate for Accessories item', 'Unit', 'Total Value', 'NCL-26087', 'PI-55', 'Total Purchase', 'Diff.- USD'], null, 'A4');
        $ws->fromArray([1, $jobs[0], 'ST1', 1200, 1236, 2, 2400, 'Sewing Thread', '21 Tex', 'NRG', 'Non Nominated', 0.02, 0.24, 0.43, 'Cone', 24.72, 10, null, 10, 14.72], null, 'A5');
        $ws->fromArray([null, null, null, null, null, null, null, 'Care Label', null, 'Alpha Ad', 'Nominated', 0.01, 0.12, 0.12, 'DZN', 12.36, null, 5, 5, 7.36], null, 'A6');
        $ws->fromArray(['Total Qty ', null, null, 1200, 1236, null, null, null, null, null, null, null, null, null, null, 37.08, 10, 5, 15, 22.08], null, 'A7');
        $ws->fromArray([2, null, 'ST2', 600, 618, 2, 1200, 'Main Label', null, 'New Sup Co', 'Nominated', 0.01, 0.12, 0.12, 'DZN', 6.18, 3, null, 3, 3.18], null, 'A8');
        $ws->fromArray([null, null, null, 600, 618, null, null, null, null, null, null, null, null, null, null, 6.18, 3, null, 3, 3.18], null, 'A9');
        $ws->fromArray(['Grand Total Acessories Cost', null, null, 1800, 1854, null, 3600, null, null, null, null, null, null, null, null, 43.26, 13, 5, 18, 25.26], null, 'A10');
        if ($second) {
            // A second lot sheet: J2's zipper.
            $two = $book->createSheet()->setTitle('26000');
            $two->setCellValue('A1', 'Norban Comtex Ltd.');
            $two->fromArray($heads, null, 'A4');
            $two->fromArray([1, 'J2', 'ST2', 600, 618, 2, 1200, 'Zipper', null, 'NRG', 'Non Nominated', 0.1, 1.2, 0.5, 'PCS', 5, 2, null, 2, 3], null, 'A5');
            $two->fromArray(['Grand Total Acessories Cost', null, null, 600, 618, null, 1200, null, null, null, null, null, null, null, null, 5, 2, null, 2, 3], null, 'A6');
        }
        $book->createSheet()->setTitle('Notes')->setCellValue('A1', 'nothing here');
        $path = tempnam(sys_get_temp_dir(), 'psb').'.xlsx';
        (new Xlsx($book))->save($path);

        return $this->api()->post('/api/v1/post-budget/import/upload', ['file' => new UploadedFile($path, 'NCL-TBH-028.xlsx', null, null, true)], ['Accept' => 'application/json']);
    }

    /** @param  array<string, string>  $map */
    private function preview(string $token, array $map = []): \Illuminate\Testing\TestResponse
    {
        return $this->api()->postJson("/api/v1/post-budget/budgets/{$this->no}/import/preview", ['token' => $token, 'sheet' => '52000', 'map' => $map]);
    }

    private function api(): static
    {
        $this->flushHeaders();
        ['plain' => $plain] = app(IssueApiToken::class)->forUser($this->owner, $this->delta->id, 'Test token');

        return $this->withToken($plain);
    }
}
