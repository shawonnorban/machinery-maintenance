<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mail (AnnotechERP 40) step 6 — the mail and the rest of the ERP.
 *
 * - mail_links: a mail joined to a record — an Order Summary job, a
 *   Pre-Budget, a requisition, a dev sample, an export statement, a buyer —
 *   or to the AI Import intake row it was sent to. Kept by the mail's own
 *   Message-ID within its mailbox, not by the row: a mail moved to another
 *   folder comes back as a new row with a new UID, and keeps its links.
 * - mail_services.send_via / mail_account_id: a Mail Service may send
 *   through one of the company's mailboxes instead of its own SMTP relay,
 *   so the ERP's own mail (the Order Summary day mail) leaves a copy in that
 *   mailbox's Sent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_links', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('mail_account_id')->constrained('mail_accounts')->cascadeOnDelete();
            $table->string('message_key', 500); // the Message-ID, or "uid:<folder>:<uid>" for a mail without one
            $table->string('type', 12);          // os, pb, req, ds, es, buyer, ai
            $table->string('ref', 64);           // job no, budget no, serial no, buyer code, intake row id
            $table->ulid('created_by')->nullable();
            $table->timestamps();

            $table->unique(['mail_account_id', 'message_key', 'type', 'ref']);
            $table->index(['company_id', 'type', 'ref']);
        });

        Schema::table('mail_services', function (Blueprint $table): void {
            $table->string('send_via', 8)->default('SMTP');
            $table->foreignUlid('mail_account_id')->nullable()->constrained('mail_accounts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('mail_services', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('mail_account_id');
            $table->dropColumn('send_via');
        });
        Schema::dropIfExists('mail_links');
    }
};
