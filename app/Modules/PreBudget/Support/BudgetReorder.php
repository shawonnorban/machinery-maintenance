<?php

declare(strict_types=1);

namespace App\Modules\PreBudget\Support;

use App\Shared\Files\Models\FileAttachment;
use App\Modules\OrderSummary\Models\OsOrder;
use App\Modules\PreBudget\Models\PbBom;
use App\Modules\PreBudget\Models\PbBudget;
use App\Modules\PreBudget\Models\PbBudgetLine;
use App\Modules\PreBudget\Models\PbRequisition;
use App\Shared\Formula\Formula;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Re-Order (user, 2026-11-30): a style ordered again after its budget was
 * approved gets a budget of its own, started from the approved one.
 *
 *  - source(): the buyer's latest APPROVED budget holding the style;
 *  - rows(): the new order's requisition rows — each of the approved
 *    budget's rows of that style (its parts), with the new order's cells
 *    (quantity, PO dates, JOB No …) in place of the old ones;
 *  - sourceOf() / copyInto(): Create Budget from such rows starts the new
 *    budget from the approved one — Discount/TPA, Dollar Rate, the supplier
 *    columns and each line's supplier prices and price, the Knit/Dying rates,
 *    CM, embellishment and badge per style, and the BOMs of its styles as
 *    drafts. Quantities (Need to Purchase, PI Qty) work out again from the
 *    new order; stock is answered again (stock changes); costing and BOMs
 *    are completed / made final again.
 */
final class BudgetReorder
{
    /** A requisition's cells the new order gives (or leaves empty): never taken from the old row. */
    private const FRESH = ['artwork', 'order_booking_date', 'quantity_pcs'];

    /**
     * The order's own cells: taken from the new order, never from the old row (empty when the order has none).
     * The style's cells the order also fills (Factory, Buyer, Brand, Season, Dept, Style, Item, Wash Type, PAC,
     * FOB Price) keep the old row's value when the new order leaves them empty.
     */
    private const ORDER_ONLY = ['order_type', 'job_no', 'contract_no', 'delivery_date', 'po_wise_rfi_sd_date', 'yarn_booking_date', 'quantity_ticket'];

    /** @return array{budget: PbBudget, rows: Collection<int, PbRequisition>}|null */
    public static function source(?string $buyerId, string $style): ?array
    {
        $key = MerchLists::squash($style);
        if ($buyerId === null || $key === '') {
            return null;
        }
        $budgets = PbBudget::query()->where('status', PbBudget::APPROVED)->where('buyer_id', $buyerId)
            ->orderByDesc('approved_at')->orderByDesc('created_at')->limit(300)->with('requisitions')->get();
        foreach ($budgets as $b) {
            $rows = $b->requisitions->filter(fn (PbRequisition $r) => MerchLists::squash(Formula::text($r->values['style'] ?? '')) === $key)->sortBy('serial_no')->values();
            if ($rows->isNotEmpty()) {
                return ['budget' => $b, 'rows' => $rows];
            }
        }

        return null;
    }

    /**
     * The new order's rows copied from the approved budget's: the order's
     * cells on top (the first row with its quantity and price, the others
     * without, as picking an order twice does).
     *
     * @param  array{budget: PbBudget, rows: Collection<int, PbRequisition>}  $source
     * @return list<array{values: array<string, mixed>, locked: list<string>, reorder_of: string}>
     */
    public static function rows(array $source, OsOrder $order, RequisitionSheet $sheet, ?string $artworkId): array
    {
        $drop = array_flip([...self::ORDER_ONLY, ...self::FRESH]);
        $out = [];
        foreach ($source['rows'] as $i => $r) {
            $first = $i === 0;
            $filled = OrderLink::fillFor($order, $sheet, $first);
            $values = array_merge(array_diff_key($r->values ?? [], $drop), $filled);
            // Quantity (PCS): the new order's (each part is cut for the order's pieces); none on the order — typed again.
            $pcs = Formula::num($order->values['quantity_pcs'] ?? null);
            if ($pcs !== null && $pcs > 0 && $sheet->column('quantity_pcs')) {
                $values['quantity_pcs'] = $pcs;
            }
            if (! $first) {
                foreach (OrderLink::QTY as $k) {
                    unset($values[$k]);
                }
            }
            // The order's artwork (else the old row's, copied); when neither file could be copied, the old row's as it was.
            $values['artwork'] = $artworkId ?? ($r->values['artwork'] ?? null);
            if ($values['artwork'] === null) {
                unset($values['artwork']);
            }
            $out[] = ['values' => $values, 'locked' => array_keys($filled), 'reorder_of' => $r->id];
        }

        return $out;
    }

    /** The old row's artwork as a file of its own (the new order has none). */
    public static function copyArtwork(PbRequisition $r, string $companyId, ?string $userId): ?FileAttachment
    {
        $id = $r->values['artwork'] ?? null;
        $src = is_string($id) ? FileAttachment::query()->find(strtolower($id)) : null;
        if (! $src || ! Storage::disk($src->disk)->exists($src->path)) {
            return null;
        }
        $ext = pathinfo($src->path, PATHINFO_EXTENSION);
        $path = "attachments/{$companyId}/".Str::lower((string) Str::ulid()).($ext !== '' ? ".{$ext}" : '');
        Storage::disk($src->disk)->copy($src->path, $path);
        $copy = $src->replicate();
        $copy->forceFill(['attachable_type' => 'pb_artwork', 'attachable_id' => $companyId, 'path' => $path, 'uploaded_by' => $userId])->save();

        return $copy;
    }

    /**
     * The approved budget a new budget's requisitions were copied from (the
     * approved version first, else the latest that holds them).
     *
     * @param  Collection<int, PbRequisition>  $reqs
     */
    public static function sourceOf(Collection $reqs): ?PbBudget
    {
        $ids = $reqs->pluck('reorder_of_id')->filter()->unique()->values()->all();
        if ($ids === []) {
            return null;
        }

        return PbBudget::query()->whereHas('requisitions', fn ($q) => $q->whereIn('pb_requisitions.id', $ids))
            ->orderByRaw('case when status = ? then 0 else 1 end', [PbBudget::APPROVED])->orderByDesc('approved_at')->orderByDesc('revision_no')->first();
    }

    /** The new budget started from the approved one (see the class note). */
    public static function copyInto(PbBudget $new, PbBudget $src, ?string $by): void
    {
        $new->forceFill([
            'reorder_of_id' => $src->id, 'discount_percent' => $src->discount_percent, 'dollar_rate' => $src->dollar_rate,
            'knit_note' => $src->knit_note, 'dye_note' => $src->dye_note, 'suppliers' => $src->suppliers ?: ['YARN' => [], 'WOVEN' => []], 'updated_by' => $by,
        ])->save();

        // Lines: the supplier prices and the price of each line the new budget has (by what the line stands for).
        $view = (new BudgetSheet)->view($new->fresh());
        $keys = [];
        foreach ($view['sections'] ?? [] as $section => $sec) {
            foreach ($sec['lines'] ?? [] as $l) {
                $keys[$section][$l['key']] = true;
            }
        }
        foreach ($src->lines()->get() as $line) {
            if (! isset($keys[$line->section][$line->line_key])) {
                continue;
            }
            PbBudgetLine::query()->create([
                'company_id' => $new->company_id, 'budget_id' => $new->id, 'section' => $line->section, 'line_key' => $line->line_key,
                'price' => $line->price, 'supplier_prices' => $line->supplier_prices, 'remarks' => $line->remarks,
            ]);
        }

        // Knit/Dying Costing: the fabrication rates, and each style's embellishment, CM and badge.
        $styles = $new->requisitions()->get()->map(fn (PbRequisition $r) => BomSheet::styleOf($r))->unique()->values()->all();
        foreach ($src->costs()->get() as $cost) {
            if ($cost->kind === 'STYLE' && ! in_array($cost->cost_key, $styles, true)) {
                continue;
            }
            $cost->replicate()->forceFill(['budget_id' => $new->id])->save();
        }

        // The BOMs of its styles, as drafts (made final again).
        $seq = 0;
        foreach ($src->boms()->with('styles.lines')->get() as $bom) {
            $keep = $bom->styles->filter(fn ($st) => in_array($st->style, $styles, true));
            if ($keep->isEmpty()) {
                continue;
            }
            $nb = PbBom::query()->create(['company_id' => $new->company_id, 'budget_id' => $new->id, 'seq' => ++$seq, 'status' => PbBom::DRAFT, 'version' => 1, 'created_by' => $by, 'updated_by' => $by]);
            foreach ($keep as $st) {
                $ns = $st->replicate()->forceFill(['bom_id' => $nb->id, 'budget_id' => $new->id]);
                $ns->save();
                foreach ($st->lines as $line) {
                    $line->replicate()->forceFill(['bom_style_id' => $ns->id])->save();
                }
            }
        }
    }
}
