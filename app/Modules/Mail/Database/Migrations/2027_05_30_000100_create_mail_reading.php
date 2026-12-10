<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Mail (AnnotechERP 40) step 3 — the mail screen (plan 40/01 §7):
 *
 *  - mail_levels / mail_level_accounts: each person's own groups of the
 *    mailboxes given to them (Accounts, Merch, HR …), shown under Inbox
 *    with their unread counts (Norban's Levels; user, 2026-12-05).
 *  - mail_pending_actions: what a person did here (read, flag, move, delete)
 *    waiting to reach the server. Done here at once; the server follows on
 *    the mail queue, and sync sends them first and leaves those mails' flags
 *    alone until they are through — so a quick sync never undoes a click.
 *  - mail_messages.hidden_at: moved or deleted here, gone from the lists,
 *    the row kept until the server has done the same (put back if it fails).
 *  - mail_messages.search: full-text over subject, sender and text — the
 *    'simple' configuration splits on spaces, so Bangla words are found too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_levels', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('color', 16)->default('indigo');
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'name'], 'mail_levels_name_unique');
        });

        Schema::create('mail_level_accounts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('mail_level_id')->constrained('mail_levels')->cascadeOnDelete();
            $table->foreignUlid('mail_account_id')->constrained('mail_accounts')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['mail_level_id', 'mail_account_id'], 'mail_level_accounts_unique');
        });

        Schema::create('mail_pending_actions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('mail_account_id')->constrained('mail_accounts')->cascadeOnDelete();
            $table->foreignUlid('mail_folder_id')->constrained('mail_folders')->cascadeOnDelete();
            $table->foreignUlid('mail_message_id')->nullable()->constrained('mail_messages')->cascadeOnDelete();
            $table->unsignedBigInteger('uid');
            $table->string('action', 16); // SEEN UNSEEN FLAG UNFLAG MOVE DELETE
            $table->string('target_path', 500)->nullable(); // MOVE: where to
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->foreignUlid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['mail_account_id', 'created_at']);
        });

        Schema::table('mail_messages', function (Blueprint $table): void {
            $table->timestamp('hidden_at')->nullable();
        });
        DB::statement("ALTER TABLE mail_messages ADD COLUMN search tsvector GENERATED ALWAYS AS (
            to_tsvector('simple', coalesce(subject, '') || ' ' || coalesce(from_name, '') || ' ' || coalesce(from_email, '') || ' ' || coalesce(left(text_body, 100000), ''))
        ) STORED");
        DB::statement('CREATE INDEX mail_messages_search_idx ON mail_messages USING gin (search)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS mail_messages_search_idx');
        Schema::table('mail_messages', function (Blueprint $table): void {
            $table->dropColumn(['search', 'hidden_at']);
        });
        Schema::dropIfExists('mail_pending_actions');
        Schema::dropIfExists('mail_level_accounts');
        Schema::dropIfExists('mail_levels');
    }
};
