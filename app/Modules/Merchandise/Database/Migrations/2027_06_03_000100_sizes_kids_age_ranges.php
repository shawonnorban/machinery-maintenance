<?php

declare(strict_types=1);

use App\Modules\Merchandise\Database\Seeders\MerchandiseMasterSeed;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The kids' age ranges (1-1.5 … 13-14, user 2026-12-10) in every company's
 * Size master, as the seeder now gives a new company: in the AGE group, after
 * the …Y ages. A company that already has one by that name keeps its own.
 * Down removes these ranges again wherever nothing uses them.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        foreach (DB::table('companies')->pluck('id') as $company) {
            $have = DB::table('sizes')->where('company_id', $company)->pluck('name')->map(fn ($n) => mb_strtolower((string) $n))->all();
            $rows = [];
            foreach (MerchandiseMasterSeed::ageRanges() as $size) {
                if (! in_array(mb_strtolower($size['name']), $have, true)) {
                    $rows[] = $size + ['id' => strtolower((string) Str::ulid()), 'company_id' => $company, 'active' => true, 'comp_display_order' => 0, 'created_at' => $now, 'updated_at' => $now];
                }
            }
            if ($rows !== []) {
                DB::table('sizes')->insert($rows);
            }
        }
    }

    public function down(): void
    {
        foreach (DB::table('sizes')->where('size_group', 'AGE')->whereIn('name', MerchandiseMasterSeed::AGE_RANGES)->get(['id']) as $row) {
            try {
                DB::transaction(fn () => DB::table('sizes')->where('id', $row->id)->delete());
            } catch (\Illuminate\Database\QueryException) {
                // In use: kept.
            }
        }
    }
};
