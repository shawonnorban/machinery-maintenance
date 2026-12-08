<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Post-Budget issues (AnnotechERP 41): what Commercial / Store issue against
 * a budget's lines — a date, who, the supplier, the PI / WO number and the
 * USD per line. Made here (step 2) because the accessories import brings a
 * running contract's earlier issues from the cost sheet's PI columns
 * (user, 2026-12-06); the issue screen comes in step 3. Also the import's
 * remembered column matches (an Excel heading → a field), per company.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('psb_issues', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('issue_no', 30);
            $table->unsignedInteger('issue_seq');
            $table->string('contract_no', 120);
            $table->foreignUlid('budget_id')->nullable()->constrained('psb_budgets')->nullOnDelete();
            $table->date('issue_date');
            $table->foreignUlid('supplier_id')->nullable()->constrained('mp_suppliers')->nullOnDelete();
            $table->string('supplier_name', 255)->nullable();
            $table->string('ref_no', 120)->nullable(); // PI / WO number
            $table->string('source', 8)->default('MANUAL'); // MANUAL | IMPORT (a cost sheet's PI column)
            $table->string('remarks', 1000)->nullable();
            $table->foreignUlid('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignUlid('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'issue_no']);
            $table->index(['company_id', 'contract_no']);
        });

        Schema::create('psb_issue_lines', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('issue_id')->constrained('psb_issues')->cascadeOnDelete();
            $table->foreignUlid('budget_line_id')->constrained('psb_budget_lines')->cascadeOnDelete();
            $table->decimal('usd', 16, 4);
            $table->timestamps();
            $table->index('budget_line_id');
        });

        Schema::create('psb_import_maps', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('heading', 255); // the Excel heading, squashed (lower case, single spaces)
            $table->string('field', 32); // job_no, item, total_value … or IGNORE
            $table->timestamps();
            $table->unique(['company_id', 'heading']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('psb_import_maps');
        Schema::dropIfExists('psb_issue_lines');
        Schema::dropIfExists('psb_issues');
    }
};
