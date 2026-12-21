<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Mail (AnnotechERP 40), corrected by the user on 2026-12-20: a mail account
 * is one person's own, set by the admin — not a mailbox shared by many.
 *
 * - mail_accounts.user_id: whose account it is; one account a person in a
 *   company. mail_account_users (many people per mailbox, "may send") goes.
 *   Of the old grants each account keeps one person and each person one
 *   account — first where the sign-in address is the mail address, then the
 *   oldest grant; what is left over waits, unowned, for the admin.
 * - Levels are no longer groups of mailboxes (one person has one) but
 *   drawers inside one's own Inbox, filled by hand: mail_level_messages. A
 *   mail sits in one level at most, by its Message-ID, so it keeps its place
 *   when the server numbers the folder anew. On the server it stays in INBOX.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_accounts', function (Blueprint $table): void {
            $table->foreignUlid('user_id')->nullable()->after('company_id')->constrained('users')->nullOnDelete();
            $table->unique(['company_id', 'user_id'], 'mail_accounts_user_unique');
        });

        $grants = DB::table('mail_account_users as g')->join('mail_accounts as a', 'a.id', '=', 'g.mail_account_id')->join('users as u', 'u.id', '=', 'g.user_id')
            ->orderByRaw('case when lower(u.email) = lower(a.email) then 0 else 1 end')->orderBy('g.created_at')->orderBy('g.id')
            ->get(['a.id as account', 'a.company_id as company', 'g.user_id as person']);
        $given = [];
        $holds = [];
        foreach ($grants as $g) {
            if (isset($given[$g->account]) || isset($holds["{$g->company}|{$g->person}"])) {
                continue;
            }
            $given[$g->account] = $holds["{$g->company}|{$g->person}"] = true;
            DB::table('mail_accounts')->where('id', $g->account)->update(['user_id' => $g->person]);
        }
        Schema::drop('mail_account_users');

        Schema::drop('mail_level_accounts');
        Schema::create('mail_level_messages', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('mail_level_id')->constrained('mail_levels')->cascadeOnDelete();
            $table->foreignUlid('mail_account_id')->constrained('mail_accounts')->cascadeOnDelete();
            $table->string('message_key', 500); // as mail_links: the Message-ID, or "uid:<folder>:<uid>"
            $table->timestamps();
            $table->unique(['mail_account_id', 'message_key'], 'mail_level_messages_unique');
            $table->index(['mail_level_id']);
        });
    }

    public function down(): void
    {
        Schema::drop('mail_level_messages');
        Schema::create('mail_level_accounts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('mail_level_id')->constrained('mail_levels')->cascadeOnDelete();
            $table->foreignUlid('mail_account_id')->constrained('mail_accounts')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['mail_level_id', 'mail_account_id'], 'mail_level_accounts_unique');
        });
        Schema::create('mail_account_users', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('mail_account_id')->constrained('mail_accounts')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->boolean('can_send')->default(true);
            $table->foreignUlid('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['mail_account_id', 'user_id'], 'mail_account_users_unique');
            $table->index(['user_id']);
        });
        foreach (DB::table('mail_accounts')->whereNotNull('user_id')->get(['id', 'company_id', 'user_id']) as $a) {
            DB::table('mail_account_users')->insert(['id' => (string) Str::ulid(), 'company_id' => $a->company_id, 'mail_account_id' => $a->id,
                'user_id' => $a->user_id, 'can_send' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        Schema::table('mail_accounts', function (Blueprint $table): void {
            $table->dropUnique('mail_accounts_user_unique');
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
