<?php

declare(strict_types=1);

namespace Tests\Feature\PreBudget;

use App\Modules\Merchandise\Models\Buyer;
use App\Modules\OrderSummary\Models\OsOrder;
use App\Modules\PreBudget\Models\PbBom;
use App\Modules\PreBudget\Models\PbBudget;
use App\Modules\PreBudget\Models\PbRequisition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Re-Order (user, 2026-11-30): a style ordered again after its budget was
 * approved — Order Summary's Re-Order copies the order with a new JOB No and
 * the PO's cells empty; Add Requisition offers the approved budget's rows of
 * the style; Create Budget from them starts from the approved budget (its
 * supplier prices, Knit/Dying rates, CM and BOMs as drafts), quantities from
 * the new order, stock and the checklist answered again.
 */
class BudgetReorderTest extends TestCase
{
    use PreBudgetFixture;
    use RefreshDatabase;

    public function test_a_reorder_copies_the_order_its_requisition_and_starts_its_budget_from_the_approved_one(): void
    {
        DB::table('pb_list_values')->insert(['id' => strtolower((string) Str::ulid()), 'company_id' => $this->delta->id, 'list' => 'ORDER_TYPE', 'name' => 'Re-Order', 'sort_order' => 20, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $first = $this->order([]);

        // The approved budget: two parts of the style (Navy and Red), a supplier price, the costing and a final BOM.
        $rows = $this->as()->postJson('/api/v1/pre-budget/requisitions', ['rows' => [
            ['order_id' => $first->id, 'values' => $this->knit()],
            ['order_id' => $first->id, 'values' => array_merge($this->knit(), ['order_color' => 'Red'])],
        ]])->assertCreated()->json('data.rows');
        $old = array_column($rows, 'id');
        $no = $this->as()->postJson('/api/v1/pre-budget/budgets', ['requisition_ids' => $old])->assertCreated()->json('data.budget_no');
        $b = $this->as()->getJson("/api/v1/pre-budget/budgets/{$no}")->json('data');
        $yarn = $b['sections']['YARN']['lines'][0]['key'];
        $style = '2261582 Basic Tee';
        $this->as()->patchJson("/api/v1/pre-budget/budgets/{$no}", ['version' => $b['version'], 'discount_percent' => 2, 'suppliers' => ['YARN' => ['Huatai Textile']],
            'lines' => [['section' => 'YARN', 'key' => $yarn, 'supplier_prices' => ['Huatai Textile' => 3.25]]]])->assertOk();
        $this->as()->putJson("/api/v1/pre-budget/budgets/{$no}/costing", ['dollar_rate' => 122, 'complete' => true,
            'fabrics' => [['fabrication' => 'Single Jersey 160 GSM', 'knit_rate' => 25, 'dye_rate' => 150]], 'styles' => [['style' => $style, 'cm_per_dz' => 7, 'emb_per_dz' => 1.5]]])->assertOk();
        DB::table('pb_accessory_items')->insert(['id' => strtolower((string) Str::ulid()), 'company_id' => $this->delta->id, 'code' => 'ACC-1', 'name' => 'Care Label', 'uom' => 'PCS', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->as()->postJson("/api/v1/pre-budget/budgets/{$no}/boms", ['final' => true, 'styles' => [['style' => $style, 'lines' => [
            ['item' => 'Care Label', 'supplier' => 'Huatai Textile', 'nominated' => 'Nominated', 'rate' => 0.03, 'unit' => 'PCS', 'body_cons' => 1, 'extra_percent' => 2],
        ]]]])->assertCreated();
        PbBudget::query()->where('budget_no', $no)->update(['status' => PbBudget::APPROVED, 'approved_at' => now()]);
        $approved = $this->as()->getJson("/api/v1/pre-budget/budgets/{$no}")->json('data');

        // Order Summary → Re-Order: Order Type Re-Order, the next JOB No, the PO's own cells empty, the style's kept.
        $copy = $this->as()->postJson('/api/v1/order-summary/orders/reorder', ['ids' => [$first->id]])->assertCreated()->json('data.rows.0');
        $again = OsOrder::query()->find($copy['id']);
        $this->assertSame('Re-Order', $again->values['order_type']);
        $this->assertSame(['26NCL00416'], $again->values['job_no']);
        $this->assertArrayNotHasKey('quantity_ticket', $again->values);
        $this->assertArrayNotHasKey('shipout_date', $again->values);
        $this->assertArrayNotHasKey('shipment_status', $again->values);
        $this->assertSame(['2261582 Basic Tee'], $again->values['style_number_name']);
        $this->assertSame('Single Jersey', $again->values['fabric_type']);
        // The merchandiser fills the new PO's quantity and date.
        // …and has no Brand on it: the style's Brand stays from the approved budget's rows.
        $again->forceFill(['values' => array_merge(array_diff_key($again->values, ['brand' => 1]), ['quantity_ticket' => 1500, 'quantity_pcs' => 3000, 'shipout_date' => '2027-03-01', 'po_number' => ['PO-9']])])->save();

        // Add Requisition: picking it offers the approved budget; its rows come copied with the new order's cells.
        $pick = $this->as()->postJson('/api/v1/pre-budget/orders/pick', ['order_id' => $again->id])->assertOk()->json('data');
        $this->assertSame(['budget_no' => $no, 'rows' => 2], array_intersect_key($pick['reorder'], ['budget_no' => 1, 'rows' => 1]));
        $this->assertNull($this->as()->postJson('/api/v1/pre-budget/orders/pick', ['order_id' => $this->order(['style_number_name' => ['9999999 New Style'], 'job_no' => ['26NCL00500']])->id])->json('data.reorder'));
        $copied = $this->as()->postJson('/api/v1/pre-budget/orders/reorder', ['order_id' => $again->id])->assertOk()->json('data');
        $this->assertSame($no, $copied['budget_no']);
        $this->assertCount(2, $copied['rows']);
        [$a, $c] = $copied['rows'];
        $this->assertSame($old, [$a['reorder_of'], $c['reorder_of']]);
        $this->assertSame(['Re-Order', ['26NCL00416'], 1500, '2027-03-01'], [$a['values']['order_type'], $a['values']['job_no'], $a['values']['quantity_ticket'], $a['values']['delivery_date']]);
        $this->assertSame(['Navy', 'Red'], [$a['values']['order_color'][0]['color'], $c['values']['order_color'][0]['color']]);
        $this->assertEquals(5, $a['values']['cad_consumption']);
        $this->assertSame('Clockhouse', $a['values']['brand']);
        $this->assertEquals([3000, 3000], [$a['values']['quantity_pcs'], $c['values']['quantity_pcs']]); // the new order's pieces
        $this->assertArrayNotHasKey('quantity_ticket', $c['values']); // another part: the quantity stays on the first row
        $this->assertContains('job_no', $a['locked']);

        // Saved with where each row came from; Create Budget from them starts from the approved budget.
        $new = $this->as()->postJson('/api/v1/pre-budget/requisitions', ['rows' => array_map(fn ($r) => ['order_id' => $again->id, 'reorder_of' => $r['reorder_of'], 'values' => $r['values']], $copied['rows'])])
            ->assertCreated()->json('data.rows');
        $ids = array_column($new, 'id');
        $this->assertSame($old, PbRequisition::query()->whereKey($ids)->orderBy('serial_no')->pluck('reorder_of_id')->all());
        $re = $this->as()->postJson('/api/v1/pre-budget/budgets', ['requisition_ids' => $ids])->assertCreated()->json('data.budget_no');
        $this->assertNotSame($no, $re);
        $d = $this->as()->getJson("/api/v1/pre-budget/budgets/{$re}")->assertOk()->json('data');
        $this->assertSame($no, $d['reorder_of']);
        $this->assertSame('DRAFT', $d['status']);
        $line = $d['sections']['YARN']['lines'][0];
        $this->assertSame($yarn, $line['key']);
        $this->assertEquals(3.25, $line['price']);
        $this->assertEquals(['Huatai Textile' => 3.25], $line['supplier_prices']);
        $this->assertGreaterThan($approved['sections']['YARN']['lines'][0]['total_req'], $line['total_req']); // 1500 tickets, not 1000
        $this->assertEquals(2, $d['fob']['discount_percent']);
        $this->assertEquals(25, $d['costing']['fabrics'][0]['knit_rate']);
        $this->assertEquals([7, 1.5], [$d['costing']['styles'][0]['cm_per_dz'], $d['costing']['styles'][0]['emb_per_dz']]);
        // Done again: costing completed, stock answered, BOMs made final — the copies wait as drafts.
        $this->assertSame([false, false, false], [$d['check']['costing'], $d['check']['stock'], $d['check']['bom']]);
        $bom = PbBom::query()->where('budget_id', PbBudget::query()->where('budget_no', $re)->value('id'))->with('styles.lines')->first();
        $this->assertSame(PbBom::DRAFT, $bom->status);
        $this->assertSame([$style], $bom->styles->pluck('style')->all());
        $this->assertCount(1, $bom->styles[0]->lines);
        $this->assertSame('Care Label', $bom->styles[0]->lines[0]->values['item']);
        // The approved budget is left as it was.
        $this->assertSame('APPROVED', $this->as()->getJson("/api/v1/pre-budget/budgets/{$no}")->json('data.status'));
        // Lists name the budget it re-orders.
        $this->assertSame($no, collect($this->as()->getJson('/api/v1/pre-budget/budgets')->json('data'))->firstWhere('budget_no', $re)['reorder_of']);
        $this->assertSame($no, collect($this->as()->getJson('/api/v1/pre-budget/budgets/work?kind=costing')->json('data'))->firstWhere('budget_no', $re)['reorder_of']);
    }

    /** An Order Summary row (stored straight, as the sheet keeps it). */
    private function order(array $over): OsOrder
    {
        $values = array_merge([
            'factory' => 'NCL', 'buyer' => 'C&A', 'brand' => 'Clockhouse', 'season_quarter' => 'SS-26', 'department' => 'Mens', 'style_number_name' => ['2261582 Basic Tee'],
            'order_type' => 'Confirmed PO', 'job_no' => ['26NCL00415'], 'po_number' => ['PO-1'], 'shipout_date' => '2027-01-05',
            'po_wise_rfi_sd' => '2026-12-05', 'item' => 'T-Shirt', 'wash_info_at_garmenting' => 'Normal Wash', 'fabric_type' => 'Single Jersey',
            'quantity_ticket' => 1000, 'pac' => 2, 'quantity_pcs' => 2000, 'fob' => 3.5, 'fabric_category' => 'Knit', 'shipment_status' => 'Shipment Pending',
        ], $over);

        return OsOrder::query()->create([
            'serial_no' => (int) OsOrder::query()->max('serial_no') + 1, 'buyer_id' => Buyer::query()->where('short_name', 'C&A')->value('id'),
            'values' => array_filter($values, fn ($v) => $v !== null), 'version' => 1,
        ]);
    }
}
