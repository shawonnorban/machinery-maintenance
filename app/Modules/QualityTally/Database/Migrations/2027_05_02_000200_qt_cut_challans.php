<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cutting's challan to sewing (user, 2026-11-28: "কাটিং ওয়ায়েজ কোয়ান্টিটি ফুল
 * ফিল এন্টি করে চালান করতে হবে, তারপর সুইং শুরু করতে পারবে"): once a job's
 * bundles cover the order quantity and every part of every bundle has passed,
 * cutting sends it on one challan; only then may sewing be given the job.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('qt_cut_challans', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('challan_no', 30);
            $table->foreignUlid('job_id')->constrained('qt_jobs')->cascadeOnDelete();
            $table->ulid('line_id')->nullable(); // the sewing line it goes to, when known
            $table->date('challan_date');
            $table->unsignedInteger('qty');      // pieces sent
            $table->unsignedInteger('bundles');
            $table->string('remarks', 255)->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'challan_no']);
            $table->unique(['company_id', 'job_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('qt_cut_challans');
    }
};
