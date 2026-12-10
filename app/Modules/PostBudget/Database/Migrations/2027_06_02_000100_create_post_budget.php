<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Post-Budget (AnnotechERP 41, plan 2026-12-06): a contract's budget, typed by
 * the merchandiser once the order's post-budget is settled. One budget is one
 * lot of the contract (one row of Norban's "Statement of Budget Sheet"): its
 * jobs, and per job a USD line for each head — Yarn, Woven Fabric, AOP,
 * Embellishment, Knitting, Dyeing, CM — and one line per accessory item
 * (imported from the merchandiser's Excel, step 2). Commercial / Store issue
 * against these lines later (step 3). Everything is counted in USD. Kept
 * apart from Pre-Budget (pb_*); the two are compared in a later step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('psb_budgets', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('budget_no', 40); // PSB-<buyer>-<MMYY>-<seq>
            $table->unsignedInteger('budget_seq');
            $table->unsignedSmallInteger('revision_no')->default(0);
            $table->ulid('parent_id')->nullable();
            $table->string('status', 12)->default('OPEN'); // OPEN | REVISED | CLOSED | LEGACY
            $table->string('contract_no', 120);
            $table->foreignUlid('buyer_id')->nullable()->constrained('buyers')->nullOnDelete();
            $table->string('buyer_name', 120)->nullable();
            $table->date('budget_date');
            $table->string('remarks', 1000)->nullable();
            $table->jsonb('values')->nullable(); // the Statement sheet's own typed columns (Column Setup, step 4)
            $table->unsignedInteger('version')->default(1);
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['company_id', 'budget_no', 'revision_no']);
            $table->index(['company_id', 'contract_no']);
            $table->index(['company_id', 'status']);
        });

        Schema::table('psb_budgets', function (Blueprint $table): void {
            $table->foreign('parent_id')->references('id')->on('psb_budgets')->nullOnDelete();
        });

        Schema::create('psb_budget_jobs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('budget_id')->constrained('psb_budgets')->cascadeOnDelete();
            $table->foreignUlid('os_order_id')->nullable()->constrained('os_orders')->nullOnDelete(); // null: typed by hand (not in Order Summary)
            $table->string('job_no', 60);
            $table->string('style', 255)->nullable();
            $table->decimal('qty', 16, 3)->default(0); // pcs
            $table->decimal('fob_value', 16, 4)->default(0); // USD
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['budget_id', 'job_no']);
            $table->index(['company_id', 'job_no']);
        });

        Schema::create('psb_budget_lines', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('budget_id')->constrained('psb_budgets')->cascadeOnDelete();
            $table->foreignUlid('budget_job_id')->constrained('psb_budget_jobs')->cascadeOnDelete();
            $table->string('head', 8); // YARN | WOVEN | AOP | EMB | KNIT | DYE | CM | ACC
            $table->foreignUlid('accessory_item_id')->nullable()->constrained('pb_accessory_items')->nullOnDelete();
            $table->string('item_name', 255)->nullable(); // an accessory's name as budgeted
            $table->foreignUlid('supplier_id')->nullable()->constrained('mp_suppliers')->nullOnDelete();
            $table->decimal('usd', 16, 4)->default(0);
            $table->jsonb('info')->nullable(); // unit, qty, rate, cost/pc, cost/dz, nominated, excess % … (accessories), a kg / yds note
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['budget_job_id', 'head']);
            $table->index(['company_id', 'head']);
        });

        Schema::create('psb_changes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('subject', 12); // BUDGET (ISSUE later)
            $table->ulid('subject_id');
            $table->foreignUlid('buyer_id')->nullable()->constrained('buyers')->nullOnDelete();
            $table->string('kind', 16); // CREATE | EDIT | DELETE …
            $table->string('column_key', 64)->nullable();
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->ulid('batch');
            $table->foreignUlid('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('changed_at');
            $table->index(['company_id', 'subject', 'subject_id']);
            $table->index(['company_id', 'changed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('psb_changes');
        Schema::dropIfExists('psb_budget_lines');
        Schema::dropIfExists('psb_budget_jobs');
        Schema::dropIfExists('psb_budgets');
    }
};
