<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Post-Budget → Statement (AnnotechERP 41, step 4, user 2026-12-07: full
 * Column Setup): the Statement of Budget sheet's groups, columns and their
 * history, as Order Summary's. Its rows are the budgets: the figures worked
 * out from a budget's lines and issues are kept in psb_budgets.values (so a
 * header filter and the totals read them like any column), beside the
 * columns typed on the sheet and the formula columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('psb_groups', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('code', 32);
            $table->string('name', 120);
            $table->unsignedInteger('sort_order')->default(0);
            $table->string('tone', 16)->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'code']);
        });

        Schema::create('psb_columns', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('group_id')->constrained('psb_groups')->restrictOnDelete();
            $table->string('key', 64);
            $table->string('label', 120);
            $table->unsignedInteger('sort_order')->default(0);
            $table->string('type', 16)->default('text');
            $table->string('source', 64)->nullable();
            $table->boolean('multiple')->default(false);
            $table->string('prefix', 12)->nullable();
            $table->string('suffix', 12)->nullable();
            $table->unsignedTinyInteger('decimals')->nullable();
            $table->unsignedSmallInteger('width')->default(130);
            $table->boolean('vertical')->default(false);
            $table->boolean('frozen')->default(false);
            $table->boolean('required')->default(false);
            $table->text('formula')->nullable();
            $table->json('color_rules')->nullable();
            $table->string('text_tone', 16)->nullable();
            $table->boolean('bold')->default(false);
            $table->string('kpi', 8)->nullable();
            $table->string('pair_reduce', 8)->nullable();
            $table->json('role_access')->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('hidden')->default(false);
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'key']);
            $table->unique(['company_id', 'label']);
        });

        Schema::create('psb_column_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('column_key', 64);
            $table->string('action', 16);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->unsignedInteger('recalculated')->nullable();
            $table->foreignUlid('by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('at');
            $table->index(['company_id', 'at']);
        });

        DB::statement('CREATE INDEX psb_budgets_values_gin ON psb_budgets USING gin ("values")');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS psb_budgets_values_gin');
        Schema::dropIfExists('psb_column_events');
        Schema::dropIfExists('psb_columns');
        Schema::dropIfExists('psb_groups');
    }
};
