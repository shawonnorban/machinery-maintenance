<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mail (AnnotechERP 40), the user on 2026-12-21: mail is kept on each
 * person's own PC, as Outlook keeps its .pst, and the ERP server holds
 * little. A browser cannot speak IMAP, so the ERP server passes mail through
 * from the mail server — and, under "LIST", keeps only the list: sender,
 * subject, date, a short preview. The text, the pictures in it and the
 * attachments come from the mail server when opened, and stay in the
 * browser (12 months, and optionally a folder the person chooses).
 *
 * - mail_hosts.keep_mode: LIST (the list only) | ALL (as before: text 12
 *   months, small attachments 90 days). LIST for every server.
 * - mail_messages.body_parts: where the text parts are in the mail (section,
 *   encoding, charset, size), so they can be fetched later without asking
 *   the server for the structure again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_hosts', function (Blueprint $table): void {
            $table->string('keep_mode', 8)->default('LIST');
        });
        Schema::table('mail_messages', function (Blueprint $table): void {
            $table->json('body_parts')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mail_messages', function (Blueprint $table): void {
            $table->dropColumn('body_parts');
        });
        Schema::table('mail_hosts', function (Blueprint $table): void {
            $table->dropColumn('keep_mode');
        });
    }
};
