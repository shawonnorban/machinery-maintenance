<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Need to Purchase is read only now (user, 2026-12-20): always Total Req less
 * Use from Stock. A budget still being made (Draft or Returned) loses any
 * value typed there before, so it is worked out again like every other line;
 * a budget sent for approval, approved, revised or cancelled keeps what it
 * was sent and approved with. Nothing to bring back on down.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('pb_budget_lines')
            ->whereNotNull('need_to_purchase')
            ->whereIn('budget_id', DB::table('pb_budgets')->whereIn('status', ['DRAFT', 'RETURNED'])->select('id'))
            ->update(['need_to_purchase' => null, 'updated_at' => now()]);
    }

    public function down(): void
    {
        // The typed values are not kept anywhere: nothing to restore.
    }
};
