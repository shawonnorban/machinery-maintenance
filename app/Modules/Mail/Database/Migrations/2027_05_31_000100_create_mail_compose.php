<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Mail (AnnotechERP 40) step 4 — writing and sending (plan 40/01 §3.3, §4, §7):
 *
 *  - mail_outgoing: one mail being written or sent, from draft to sent —
 *    DRAFT (autosaved while written), QUEUED (Send pressed; the mail queue
 *    sends it), SENDING, SENT (kept a while; the server's Sent has the copy),
 *    FAILED (tried three times; back with the reason, to fix and send again).
 *    One table, so a draft never has to be matched to its outbox row.
 *  - mail_uploads: files a person attached while writing, streamed to disk
 *    (up to 150 MB, past a server action's 1 MB and the proxy's 10 MB).
 *  - mail_shared_files: a file too big for the mail server (Norban's takes
 *    30 MB a mail) goes as a link that stops working after 30 days, each
 *    download counted.
 *  - mail_signatures, mail_contacts: each person's own signatures (one for
 *    new mail, one for replies) and address book.
 *  - mail_hosts.footer_*: the line under every mail sent — the company's
 *    name unless written otherwise (user, 2026-12-05).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_outgoing', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('mail_account_id')->constrained('mail_accounts')->cascadeOnDelete();
            $table->string('status', 12)->default('DRAFT'); // DRAFT QUEUED SENDING SENT FAILED
            $table->string('mode', 12)->default('NEW'); // NEW REPLY REPLY_ALL FORWARD
            $table->foreignUlid('source_message_id')->nullable()->constrained('mail_messages')->nullOnDelete();
            $table->json('to')->nullable(); // [{name, email}]
            $table->json('cc')->nullable();
            $table->json('bcc')->nullable();
            $table->text('subject')->nullable();
            $table->longText('html')->nullable();
            $table->json('upload_ids')->nullable();
            $table->json('forward_attachment_ids')->nullable(); // the original's attachments, on a forward
            $table->string('in_reply_to', 500)->nullable();
            $table->text('references')->nullable();
            $table->string('message_id', 255)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status']);
            $table->index(['status', 'next_attempt_at']);
        });

        Schema::create('mail_uploads', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('filename');
            $table->string('mime', 160)->nullable();
            $table->unsignedBigInteger('size');
            $table->string('path');
            $table->timestamps();
        });

        Schema::create('mail_shared_files', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('mail_outgoing_id')->constrained('mail_outgoing')->cascadeOnDelete();
            $table->string('filename');
            $table->string('mime', 160)->nullable();
            $table->unsignedBigInteger('size');
            $table->string('path');
            $table->timestamp('expires_at');
            $table->unsignedInteger('downloads')->default(0);
            $table->timestamp('last_downloaded_at')->nullable();
            $table->timestamps();
        });

        Schema::create('mail_signatures', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 60);
            $table->text('html');
            $table->boolean('for_new')->default(false);
            $table->boolean('for_reply')->default(false);
            $table->timestamps();
            $table->unique(['user_id', 'name'], 'mail_signatures_name_unique');
        });

        Schema::create('mail_contacts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name')->nullable();
            $table->string('email');
            $table->string('organisation')->nullable();
            $table->string('phone', 40)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'email'], 'mail_contacts_email_unique');
        });

        Schema::table('mail_hosts', function (Blueprint $table): void {
            $table->boolean('footer_enabled')->default(true);
            $table->string('footer_text', 200)->nullable(); // null: the company's name
            $table->unsignedSmallInteger('link_over_mb')->default(20); // files past this go as a link
        });
    }

    public function down(): void
    {
        Schema::table('mail_hosts', function (Blueprint $table): void {
            $table->dropColumn(['footer_enabled', 'footer_text', 'link_over_mb']);
        });
        Schema::dropIfExists('mail_contacts');
        Schema::dropIfExists('mail_signatures');
        Schema::dropIfExists('mail_shared_files');
        Schema::dropIfExists('mail_uploads');
        Schema::dropIfExists('mail_outgoing');
    }
};
