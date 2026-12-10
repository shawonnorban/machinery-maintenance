<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Mail (AnnotechERP 40) step 1 — mailbox setup (plan 40/01 §7):
 *
 *  - mail_hosts: the company's mail server (Norban: their own Postfix/Dovecot
 *    at mail.norbangroup.com) — IMAP and SMTP ends, the Dovecot master user
 *    (user, 2026-12-05: one login opens every mailbox, so 300+ passwords are
 *    never kept and a staff password change does not stop sync), and the
 *    certificates an admin approved by their SHA-256 fingerprint.
 *  - mail_accounts: one mailbox (an address on that server) and its last
 *    login test.
 *  - mail_account_users: who may use a mailbox, and whether they may send
 *    from it. Being here — not a permission — is what shows a mailbox.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_hosts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('imap_host');
            $table->unsignedSmallInteger('imap_port')->default(993);
            $table->string('imap_encryption', 16)->default('ssl'); // ssl | starttls — never none
            $table->string('smtp_host');
            $table->unsignedSmallInteger('smtp_port')->default(587);
            $table->string('smtp_encryption', 16)->default('starttls');
            $table->string('auth_mode', 16)->default('MASTER'); // MASTER (Dovecot master user) | MAILBOX (each mailbox its own password)
            $table->string('master_user')->nullable();
            $table->text('master_password')->nullable(); // encrypted
            $table->string('master_separator', 4)->default('*'); // Dovecot auth_master_user_separator
            $table->string('imap_fingerprint', 64)->nullable(); // approved certificate, SHA-256 hex
            $table->string('smtp_fingerprint', 64)->nullable();
            $table->json('imap_certificate')->nullable(); // last probe: subject, issuer, valid_to, trusted …
            $table->json('smtp_certificate')->nullable();
            $table->json('imap_capabilities')->nullable(); // after a mailbox login: IDLE, CONDSTORE …
            $table->json('smtp_capabilities')->nullable(); // EHLO after TLS: SIZE, AUTH …
            $table->unsignedBigInteger('smtp_size_limit')->nullable(); // bytes, from SIZE
            $table->timestamp('probed_at')->nullable();
            $table->timestamp('trusted_at')->nullable();
            $table->foreignUlid('trusted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('active')->default(true);
            $table->text('remarks')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'name'], 'mail_hosts_name_unique');
        });

        Schema::create('mail_accounts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUlid('mail_host_id')->constrained('mail_hosts')->restrictOnDelete();
            $table->string('email'); // lower case
            $table->string('display_name')->nullable();
            $table->string('login'); // the server's user name (Norban: the part before @)
            $table->text('password')->nullable(); // encrypted; only when the server is MAILBOX
            $table->string('status', 16)->default('NEW'); // NEW | OK | LOGIN | CERTIFICATE | UNREACHABLE — the last test
            $table->text('last_error')->nullable();
            $table->timestamp('tested_at')->nullable();
            $table->unsignedInteger('inbox_messages')->nullable(); // seen on the last test
            $table->boolean('sync_enabled')->default(true);
            $table->unsignedSmallInteger('history_months')->default(12);
            $table->unsignedSmallInteger('auto_download_mb')->default(10);
            $table->boolean('active')->default(true);
            $table->text('remarks')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'email'], 'mail_accounts_email_unique');
            $table->index(['mail_host_id', 'active']);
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
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_account_users');
        Schema::dropIfExists('mail_accounts');
        Schema::dropIfExists('mail_hosts');
    }
};
