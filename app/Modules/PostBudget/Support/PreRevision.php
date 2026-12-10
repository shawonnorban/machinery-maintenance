<?php

declare(strict_types=1);

namespace App\Modules\PostBudget\Support;

use App\Modules\Erp\Support\SheetNotices;
use App\Modules\PostBudget\Models\PsbBudget;
use App\Modules\PreBudget\Models\PbBudget;
use Illuminate\Support\Collection;

/**
 * A post-budget follows its pre-budget's revise (AnnotechERP 41 step 6, user
 * 2026-12-07). While the pre-budget has a newer revision that is still a
 * draft, waiting for approval or returned, the post-budget is "revising":
 * no new issue against it. Once that revision is approved it is "ready": the
 * merchandiser is told and revises the post-budget (PostRevise); issue stays
 * held until then. A cancelled revision does not count.
 */
final class PreRevision
{
    /**
     * Where the post-budget stands against its pre-budget's revisions: null
     * (nothing newer), or the newer revision and its state.
     *
     * @return array{state: string, pre: PbBudget, pre_no: string, pre_status: string}|null
     */
    public static function state(PsbBudget $b): ?array
    {
        if (! $b->pre_budget_id || ! ($pre = PbBudget::query()->find($b->pre_budget_id))) {
            return null;
        }
        $newer = PbBudget::query()->where('budget_no', $pre->budget_no)->where('revision_no', '>', $pre->revision_no)
            ->where('status', '<>', PbBudget::CANCELLED)->orderByDesc('revision_no')->first();
        if (! $newer) {
            return null;
        }

        return ['state' => $newer->status === PbBudget::APPROVED ? 'ready' : 'revising', 'pre' => $newer, 'pre_no' => $newer->label(), 'pre_status' => $newer->status];
    }

    /** The state as the screens show it (no model). @return array{state: string, pre_no: string, pre_status: string}|null */
    public static function info(PsbBudget $b): ?array
    {
        $s = self::state($b);

        return $s ? ['state' => $s['state'], 'pre_no' => $s['pre_no'], 'pre_status' => $s['pre_status']] : null;
    }

    /**
     * The budgets of a set whose issue is held, each with its state.
     *
     * @param  Collection<int, PsbBudget>  $budgets
     * @return array<string, array{state: string, pre_no: string, pre_status: string}> budget id => state
     */
    public static function held(Collection $budgets): array
    {
        $out = [];
        foreach ($budgets as $b) {
            if ($s = self::info($b)) {
                $out[$b->id] = $s;
            }
        }

        return $out;
    }

    /**
     * A pre-budget approved for the first time (step 7): its merchandiser (who
     * made it and who last changed it) is told to make its post-budget —
     * unless one is made already.
     */
    private static function firstApproved(PbBudget $pb): void
    {
        if (PsbBudget::query()->whereIn('pre_budget_id', PbBudget::query()->where('budget_no', $pb->budget_no)->select('id'))->exists()) {
            return;
        }
        $styles = $pb->requisitions()->get(['pb_requisitions.id', 'pb_requisitions.values'])->map(fn ($r) => mb_strtoupper(trim((string) ($r->values['style'] ?? ''))))->filter()->unique()->count();
        $url = rtrim((string) config('tenancy.frontend_url'), '/').'/post-budget/budget?pre='.rawurlencode($pb->label());
        SheetNotices::send(array_values(array_unique(array_filter([$pb->created_by, $pb->updated_by]))), 'PSB_POST_NEEDED', fn (string $locale) => [
            'pre' => $pb->label(), 'buyer' => $pb->buyer_name ?? '—', 'contract' => $pb->contract_no ?? '—', 'styles' => $styles,
        ], $url, 'INFO', null, 'PRE_BUDGET', $pb->id);
    }

    /**
     * A pre-budget revision just approved: the post-budget made from an
     * earlier revision of it is told to its merchandiser (who made and who
     * last changed it) — revise it; issue is held till then.
     */
    public static function approved(PbBudget $pb): void
    {
        if ((int) $pb->revision_no < 1) {
            self::firstApproved($pb);

            return;
        }
        $earlier = PbBudget::query()->where('budget_no', $pb->budget_no)->where('revision_no', '<', $pb->revision_no)->pluck('id');
        foreach (PsbBudget::query()->whereIn('pre_budget_id', $earlier)->get() as $b) {
            $url = rtrim((string) config('tenancy.frontend_url'), '/').'/post-budget/revise?budget='.rawurlencode($b->label());
            SheetNotices::send(array_values(array_unique(array_filter([$b->created_by, $b->updated_by]))), 'PSB_REVISE_NEEDED', fn (string $locale) => [
                'budget' => $b->label(), 'pre' => $pb->label(), 'buyer' => $b->buyer_name ?? '—', 'contract' => $b->contract_no,
            ], $url, 'WARNING', null, 'POST_BUDGET', $b->id);
        }
    }
}
