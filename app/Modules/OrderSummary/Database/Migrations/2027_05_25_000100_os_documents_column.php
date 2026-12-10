<?php

declare(strict_types=1);

use App\Modules\OrderSummary\Support\OrderDocuments;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Order Summary's Document column (user, 2026-12-04): after Remarks, an
 * order's files under the names of the new OS_DOCUMENT_TYPE list (Tech Pack,
 * Measurement Spec, the sample comments e-mails, Costing, Other …). The list
 * is made here too, so a server needs no seeder run for it; added to every
 * company's sheet that has a Remarks column.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = DB::table('lookup_tables')->whereNull('company_id')->where('code', OrderDocuments::LOOKUP)->value('id');
        if ($table === null) {
            $table = Str::lower((string) Str::ulid());
            DB::table('lookup_tables')->insert([
                'id' => $table, 'company_id' => null, 'code' => OrderDocuments::LOOKUP, 'name' => 'Order Summary – Document Type',
                'description' => 'Order Summary dropdown list (Norban Base Module).', 'is_system' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        foreach (OrderDocuments::KINDS as $i => $name) {
            $code = substr(trim((string) preg_replace('/[^A-Z0-9]+/', '_', strtoupper($name)), '_'), 0, 48);
            if (! DB::table('lookup_values')->where('lookup_table_id', $table)->where('code', $code)->exists()) {
                DB::table('lookup_values')->insert([
                    'id' => Str::lower((string) Str::ulid()), 'company_id' => null, 'lookup_table_id' => $table, 'code' => $code, 'name' => $name,
                    'name_bn' => null, 'sort_order' => ($i + 1) * 10, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        foreach (DB::table('os_columns')->where('key', 'remarks')->get(['company_id', 'group_id', 'sort_order']) as $remarks) {
            if (DB::table('os_columns')->where('company_id', $remarks->company_id)->where('key', OrderDocuments::KEY)->exists()) {
                continue;
            }
            // Right after Remarks: the columns behind it in its group (Budget Status) move one place on.
            DB::table('os_columns')->where('company_id', $remarks->company_id)->where('group_id', $remarks->group_id)->where('sort_order', '>', $remarks->sort_order)->increment('sort_order', 10);
            DB::table('os_columns')->insert([
                'id' => Str::lower((string) Str::ulid()), 'company_id' => $remarks->company_id, 'group_id' => $remarks->group_id, 'key' => OrderDocuments::KEY, 'label' => 'Document',
                'sort_order' => $remarks->sort_order + 10, 'type' => 'documents', 'width' => 110, 'source' => 'lookup:'.OrderDocuments::LOOKUP,
                'is_system' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('os_columns')->where('key', OrderDocuments::KEY)->delete();
    }
};
