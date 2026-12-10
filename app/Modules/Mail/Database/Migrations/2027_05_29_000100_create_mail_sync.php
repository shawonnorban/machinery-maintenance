<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Mail (AnnotechERP 40) step 2 — sync (plan 40/01 §3.1, §3.4, §7):
 *
 *  - mail_folders: the server's folders of one mailbox and where sync stands
 *    in each — UIDVALIDITY, the highest UID brought in (forward sync), the
 *    lowest (backfill walks down from it to the history window), and the
 *    counts the screens show without counting rows.
 *  - mail_messages: one mail's list data (ENVELOPE, flags, size, preview,
 *    thread key); the HTML body is a gzip file, the plain text stays here
 *    for search and the preview.
 *  - mail_attachments: each part a mail carries, with its IMAP section so it
 *    can be fetched alone; stored on our disk only up to the mailbox's
 *    auto-download size and for 90 days (user, 2026-12-05).
 *  - mail_accounts gains its sync state, schedule and backoff.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_folders', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('mail_account_id')->constrained('mail_accounts')->cascadeOnDelete();
            $table->string('path', 500); // the server's own name (modified UTF-7)
            $table->string('name');
            $table->string('delimiter', 4)->nullable();
            $table->string('kind', 16)->default('other'); // inbox sent drafts trash junk archive other
            $table->boolean('selectable')->default(true);
            $table->unsignedBigInteger('uid_validity')->nullable();
            $table->unsignedBigInteger('uid_next')->nullable(); // the server's UIDNEXT at the last look
            $table->unsignedBigInteger('last_uid')->nullable(); // highest UID brought in
            $table->unsignedBigInteger('backfill_uid')->nullable(); // lowest UID brought in; older ones come in the backfill
            $table->boolean('backfill_done')->default(false);
            $table->unsignedInteger('server_messages')->default(0);
            $table->unsignedInteger('server_unseen')->default(0);
            $table->unsignedInteger('local_messages')->default(0);
            $table->unsignedInteger('local_unread')->default(0);
            $table->unsignedInteger('window_messages')->nullable(); // inside the history window on the server
            $table->timestamp('flags_checked_at')->nullable();
            $table->timestamp('reconciled_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->text('last_error')->nullable();
            $table->unsignedSmallInteger('sort')->default(50);
            $table->timestamps();
            $table->unique(['mail_account_id', 'path'], 'mail_folders_path_unique');
        });

        Schema::create('mail_messages', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('mail_account_id')->constrained('mail_accounts')->cascadeOnDelete();
            $table->foreignUlid('mail_folder_id')->constrained('mail_folders')->cascadeOnDelete();
            $table->unsignedBigInteger('uid');
            $table->string('message_id', 500)->nullable();
            $table->string('in_reply_to', 500)->nullable();
            $table->text('references')->nullable();
            $table->string('thread_key', 64)->nullable(); // the thread's first Message-ID, hashed
            $table->text('subject')->nullable();
            $table->string('from_name')->nullable();
            $table->string('from_email')->nullable();
            $table->json('to')->nullable(); // [{name, email}]
            $table->json('cc')->nullable();
            $table->json('bcc')->nullable();
            $table->json('reply_to')->nullable();
            $table->timestamp('sent_at')->nullable(); // the Date header
            $table->timestamp('received_at')->nullable(); // the server's INTERNALDATE
            $table->unsignedBigInteger('size')->default(0);
            $table->boolean('is_read')->default(false);
            $table->boolean('is_flagged')->default(false);
            $table->boolean('is_answered')->default(false);
            $table->boolean('is_draft')->default(false);
            $table->boolean('has_attachments')->default(false);
            $table->string('preview', 300)->nullable();
            $table->longText('text_body')->nullable(); // plain text, for search and the preview
            $table->string('html_file')->nullable(); // gzip of the HTML body, on the local disk
            $table->boolean('body_truncated')->default(false);
            $table->timestamps();
            $table->unique(['mail_folder_id', 'uid'], 'mail_messages_uid_unique');
            $table->index(['mail_folder_id', 'received_at']);
            $table->index(['mail_account_id', 'thread_key']);
            $table->index(['mail_account_id', 'message_id']);
        });

        Schema::create('mail_attachments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('mail_message_id')->constrained('mail_messages')->cascadeOnDelete();
            $table->string('section', 64); // IMAP body part number: 2, 1.2 …
            $table->string('filename')->nullable();
            $table->string('mime', 160)->nullable();
            $table->string('encoding', 32)->nullable();
            $table->unsignedBigInteger('size')->default(0); // as sent (encoded); the file is smaller
            $table->string('content_id')->nullable(); // inline pictures (cid:)
            $table->boolean('is_inline')->default(false);
            $table->string('state', 16)->default('REMOTE'); // REMOTE (on the mail server only) | QUEUED | STORED | FAILED
            $table->string('stored_path')->nullable();
            $table->unsignedBigInteger('stored_size')->nullable();
            $table->timestamp('stored_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->index(['state', 'stored_at']);
        });

        Schema::table('mail_accounts', function (Blueprint $table): void {
            $table->string('sync_state', 16)->default('IDLE'); // IDLE | QUEUED | RUNNING | ERROR
            $table->timestamp('next_sync_at')->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->timestamp('last_sync_ok_at')->nullable();
            $table->unsignedInteger('last_sync_ms')->nullable();
            $table->unsignedInteger('last_sync_new')->nullable();
            $table->text('sync_error')->nullable();
            $table->unsignedSmallInteger('fail_count')->default(0);
            $table->timestamp('opened_at')->nullable(); // someone had this mailbox open on the mail screen (step 3)
            $table->index(['sync_enabled', 'active', 'next_sync_at']);
        });
    }

    public function down(): void
    {
        Schema::table('mail_accounts', function (Blueprint $table): void {
            $table->dropIndex(['sync_enabled', 'active', 'next_sync_at']);
            $table->dropColumn(['sync_state', 'next_sync_at', 'last_sync_at', 'last_sync_ok_at', 'last_sync_ms', 'last_sync_new', 'sync_error', 'fail_count', 'opened_at']);
        });
        Schema::dropIfExists('mail_attachments');
        Schema::dropIfExists('mail_messages');
        Schema::dropIfExists('mail_folders');
    }
};
