<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Re-Order (user, 2026-11-30): the same style ordered again after its budget
 * was approved is budgeted on its own — a new order (new JOB No, Order Type
 * Re-Order), its requisition copied from the approved budget's, and a new
 * budget starting from that budget's prices, costing and BOMs.
 *
 *  - pb_requisitions.reorder_of_id: the approved budget's requisition a row was copied from;
 *  - pb_budgets.reorder_of_id: the approved budget a budget re-orders;
 *  - the Order Type list gets "Re-Order" in every company that has the list.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pb_requisitions', function (Blueprint $table): void {
            $table->ulid('reorder_of_id')->nullable()->after('os_order_id');
            $table->foreign('reorder_of_id')->references('id')->on('pb_requisitions')->nullOnDelete();
        });
        Schema::table('pb_budgets', function (Blueprint $table): void {
            $table->ulid('reorder_of_id')->nullable()->after('parent_id');
            $table->foreign('reorder_of_id')->references('id')->on('pb_budgets')->nullOnDelete();
        });

        $companies = DB::table('pb_list_values')->where('list', 'ORDER_TYPE')->distinct()->pluck('company_id');
        foreach ($companies as $company) {
            $has = DB::table('pb_list_values')->where('company_id', $company)->where('list', 'ORDER_TYPE')->whereRaw('lower(name) = ?', ['re-order'])->exists();
            if ($has) {
                continue;
            }
            $after = DB::table('pb_list_values')->where('company_id', $company)->where('list', 'ORDER_TYPE')->where('name', 'Confirmed PO')->value('sort_order');
            DB::table('pb_list_values')->insert([
                'id' => Str::lower((string) Str::ulid()), 'company_id' => $company, 'list' => 'ORDER_TYPE', 'name' => 'Re-Order',
                'description' => 'A confirmed repeat order of a style budgeted before (new JOB No, its own budget).',
                'sort_order' => $after !== null ? (int) $after + 5 : 55, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('pb_budgets', function (Blueprint $table): void {
            $table->dropForeign(['reorder_of_id']);
            $table->dropColumn('reorder_of_id');
        });
        Schema::table('pb_requisitions', function (Blueprint $table): void {
            $table->dropForeign(['reorder_of_id']);
            $table->dropColumn('reorder_of_id');
        });
    }
};
