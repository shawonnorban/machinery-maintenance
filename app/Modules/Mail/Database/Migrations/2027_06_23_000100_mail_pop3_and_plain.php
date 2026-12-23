<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mail (AnnotechERP 40), the user on 2026-12-23: the mail server is set the
 * way Outlook has it — POP3 on 110 and SMTP on 25, security "None" — or
 * staff used to Outlook are confused.
 *
 * - mail_hosts.incoming_protocol: imap | pop3 (Outlook's "Account Type").
 *   The imap_* columns hold the incoming end whichever it is.
 * - mail_pop_uidls: every mail a POP3 mailbox has given, by the server's
 *   UIDL — brought in (IN), older than the history window (OLD), or a copy
 *   made here (LOCAL, a sent mail). Its id is the mail's uid here: POP3 has
 *   no UIDs, and a mail moved or deleted here is never brought in again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_hosts', function (Blueprint $table): void {
            $table->string('incoming_protocol', 8)->default('imap');
        });
        Schema::create('mail_pop_uidls', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('mail_account_id')->constrained('mail_accounts')->cascadeOnDelete();
            $table->string('uidl', 120);
            $table->string('state', 8)->default('IN'); // IN | OLD | LOCAL
            $table->timestamp('created_at')->nullable();
            $table->unique(['mail_account_id', 'uidl'], 'mail_pop_uidls_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_pop_uidls');
        Schema::table('mail_hosts', function (Blueprint $table): void {
            $table->dropColumn('incoming_protocol');
        });
    }
};
