<?php

declare(strict_types=1);

namespace App\Modules\Breakdown\Services;

use App\Modules\Breakdown\Models\Breakdown;
use Illuminate\Validation\ValidationException;

/**
 * What a person reporting a breakdown is held to (user, 2026-11-28), on the
 * web form and the app alike:
 *  - a machine with a breakdown still open (reported, acknowledged, assigned,
 *    in repair, on hold) takes no second report — that one is followed up;
 *  - the job or style number the machine was running is named.
 * The ReportBreakdown action itself stays free of both, so imports, seeders
 * and recurrence history keep working as before.
 */
final class ReportGuard
{
    public const JOB_RULES = ['required', 'string', 'max:255'];

    public static function assertNoneOpen(string $assetId): void
    {
        $open = Breakdown::query()->where('asset_id', $assetId)->whereIn('status', Breakdown::OPEN_STATUSES)->orderByDesc('reported_at')->first();
        if ($open !== null) {
            throw ValidationException::withMessages([
                'asset_id' => __('breakdown.already_open', ['number' => $open->breakdown_number, 'status' => __('breakdown.status_'.strtolower($open->status))]),
            ]);
        }
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return ['production_order_reference.required' => __('breakdown.job_required')];
    }
}
