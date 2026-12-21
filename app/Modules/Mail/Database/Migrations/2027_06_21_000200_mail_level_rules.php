<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mail (AnnotechERP 40), the user on 2026-12-21: a level is a filter — "ZXY"
 * shows every mail that belongs to it, and those mails stay in the Inbox too.
 * They come in by the level's own rules (sender or domain, a word in the
 * subject, an address it went to), and by hand (dragged onto it).
 *
 * - mail_levels.rules: [{"field": "from"|"subject"|"to", "value": "…"}];
 *   a mail matching any one of them is in the level.
 * - mail_level_messages: what was added by hand. A mail may now be in
 *   several levels, so it is one row a level and a mail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_levels', function (Blueprint $table): void {
            $table->json('rules')->nullable();
        });
        Schema::table('mail_level_messages', function (Blueprint $table): void {
            $table->dropUnique('mail_level_messages_unique');
            $table->unique(['mail_level_id', 'message_key'], 'mail_level_messages_unique');
            $table->index(['mail_account_id', 'message_key']);
        });
    }

    public function down(): void
    {
        Schema::table('mail_level_messages', function (Blueprint $table): void {
            $table->dropIndex(['mail_account_id', 'message_key']);
            $table->dropUnique('mail_level_messages_unique');
            $table->unique(['mail_account_id', 'message_key'], 'mail_level_messages_unique');
        });
        Schema::table('mail_levels', function (Blueprint $table): void {
            $table->dropColumn('rules');
        });
    }
};
