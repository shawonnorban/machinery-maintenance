<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailHost;
use App\Modules\Platform\Support\LicensedModules;
use App\Modules\Tenancy\Models\Company;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TenantFixture;
use Tests\TestCase;

/**
 * Mail step 1 (AnnotechERP 40, plan 40/01 §7): the mail server with the
 * Dovecot master user (user, 2026-12-05) — its password written, never read
 * back, kept when an edit leaves it blank; a moved end forgets its approved
 * certificate; only a certificate the server itself showed can be approved.
 * Mail accounts: one a person (user, 2026-12-20); the login is the part before
 * "@", no password is kept under a master user, a login test through the
 * master user, handing one over, and 300+ people's set at once from pasted
 * lines. All of it admin only, and off with the module.
 *
 * The probe and login tests run against GreenMail (docker compose --profile
 * mail up -d mailtest) and skip when it is not up.
 */
class MailSetupTest extends TestCase
{
    use RefreshDatabase;

    private Company $delta;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        LicensedModules::forget();
        $this->delta = TenantFixture::company('Delta Apparels Ltd', 'DAL');
        TenantFixture::factory($this->delta, 'Norban Comtex Ltd', 'NCL');
        TenantFixture::actingAsTenant($this->delta);
        $this->admin = TenantFixture::user($this->delta, 'FACTORY_ADMIN', 'admin@delta.test');
        DB::table('company_modules')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->delta->id, 'module_code' => 'MAIL', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        LicensedModules::forget();
    }

    public function test_a_master_user_server_keeps_its_password_out_of_sight(): void
    {
        $this->as($this->admin)->postJson('/api/v1/erp/mail-servers', $this->server(['master_password' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors('master_user');

        $row = $this->as($this->admin)->postJson('/api/v1/erp/mail-servers', $this->server())->assertCreated()->json('data');
        $this->assertTrue($row['has_master_password']);
        $this->assertArrayNotHasKey('master_password', $row);
        $this->assertStringNotContainsString('dovecot-master-secret', json_encode($this->as($this->admin)->getJson('/api/v1/erp/mail-servers')->json()));
        $stored = DB::table('mail_hosts')->where('id', $row['id'])->value('master_password');
        $this->assertNotSame('dovecot-master-secret', $stored); // encrypted at rest

        // A blank password on an edit keeps the saved one.
        $this->as($this->admin)->patchJson("/api/v1/erp/mail-servers/{$row['id']}", ['name' => 'Norban Mail', 'master_password' => ''])->assertOk();
        $this->assertSame('dovecot-master-secret', MailHost::query()->find($row['id'])->master_password);

        // Security "None", as Outlook has it (user, 2026-12-23): allowed, and shown as such — nothing to approve.
        $this->as($this->admin)->patchJson("/api/v1/erp/mail-servers/{$row['id']}", ['imap_encryption' => 'none'])
            ->assertOk()->assertJsonPath('data.certificate_state', 'PLAIN');
        $this->as($this->admin)->patchJson("/api/v1/erp/mail-servers/{$row['id']}", ['imap_encryption' => 'tls13', 'incoming_protocol' => 'nntp'])
            ->assertUnprocessable()->assertJsonValidationErrors(['imap_encryption', 'incoming_protocol']);
    }

    public function test_only_the_certificate_the_server_showed_can_be_approved_and_a_moved_end_forgets_it(): void
    {
        $id = $this->as($this->admin)->postJson('/api/v1/erp/mail-servers', $this->server())->assertCreated()->json('data.id');
        $host = MailHost::query()->find($id);

        // Nothing seen yet: nothing to approve.
        $this->as($this->admin)->postJson("/api/v1/mail/servers/{$id}/trust", ['imap_fingerprint' => str_repeat('a', 64)])
            ->assertUnprocessable()->assertJsonValidationErrors('imap_fingerprint');

        $seen = str_repeat('b', 64);
        $host->forceFill(['imap_certificate' => ['fingerprint' => $seen, 'trusted' => false]])->save();
        $this->as($this->admin)->postJson("/api/v1/mail/servers/{$id}/trust", ['imap_fingerprint' => str_repeat('c', 64)])
            ->assertUnprocessable()->assertJsonValidationErrors('imap_fingerprint');
        $this->as($this->admin)->postJson("/api/v1/mail/servers/{$id}/trust", ['imap_fingerprint' => strtoupper($seen)])
            ->assertOk()->assertJsonPath('data.imap_fingerprint', $seen)->assertJsonPath('data.certificate_state', 'APPROVED');
        $this->assertSame($this->admin->id, $host->fresh()->trusted_by);

        // Another host shows another certificate: approve it again.
        $this->as($this->admin)->patchJson("/api/v1/erp/mail-servers/{$id}", ['imap_host' => 'mail2.norbangroup.com'])
            ->assertOk()->assertJsonPath('data.imap_fingerprint', null)->assertJsonPath('data.certificate_state', 'UNKNOWN');
    }

    public function test_the_probe_reads_both_ends_without_logging_in(): void
    {
        $this->greenMail();
        $id = $this->as($this->admin)->postJson('/api/v1/erp/mail-servers', $this->server([
            'imap_host' => 'mailtest', 'imap_port' => 3993, 'imap_encryption' => 'ssl', 'smtp_host' => 'mailtest', 'smtp_port' => 3465, 'smtp_encryption' => 'ssl',
        ]))->assertCreated()->json('data.id');

        $res = $this->as($this->admin)->postJson("/api/v1/mail/servers/{$id}/probe")->assertOk();
        $imap = $res->json('data.imap.certificate');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $imap['fingerprint']);
        $this->assertFalse($imap['trusted']); // GreenMail's own self-signed certificate
        $this->assertNotNull($res->json('data.smtp.certificate.fingerprint'));
        $this->assertSame('PENDING', $res->json('data.server.certificate_state'));

        $this->as($this->admin)->postJson("/api/v1/mail/servers/{$id}/trust", ['imap_fingerprint' => $imap['fingerprint']])
            ->assertOk()->assertJsonPath('data.certificate_state', 'APPROVED');
    }

    public function test_a_mailbox_logs_in_through_the_master_user_on_the_approved_certificate(): void
    {
        $fingerprint = $this->greenMail();
        $hostId = $this->as($this->admin)->postJson('/api/v1/erp/mail-servers', $this->server(['imap_host' => 'mailtest', 'imap_port' => 3993, 'imap_encryption' => 'ssl']))->json('data.id');
        $box = $this->as($this->admin)->postJson('/api/v1/erp/mail-mailboxes', ['mail_host_id' => $hostId, 'user_id' => $this->admin->id, 'email' => 'Shawon.MIS@norbangroup.com', 'password' => 'ignored'])
            ->assertCreated()->assertJsonPath('data.email', 'shawon.mis@norbangroup.com')->assertJsonPath('data.login', 'shawon.mis')->assertJsonPath('data.status', 'NEW')->json('data');
        $this->assertNull(DB::table('mail_accounts')->where('id', $box['id'])->value('password')); // the master user logs in

        // The certificate is not approved yet.
        $this->as($this->admin)->postJson("/api/v1/mail/mailboxes/{$box['id']}/test")->assertOk()
            ->assertJsonPath('data.result.status', 'CERTIFICATE')->assertJsonPath('data.mailbox.status', 'CERTIFICATE');

        MailHost::query()->find($hostId)->forceFill(['imap_fingerprint' => $fingerprint])->save();
        $this->assertSame('shawon.mis*dovecot-admin', MailHost::query()->find($hostId)->incomingFor(MailAccount::query()->find($box['id']))->username);
        $res = $this->as($this->admin)->postJson("/api/v1/mail/mailboxes/{$box['id']}/test")->assertOk()
            ->assertJsonPath('data.result.status', 'OK')->assertJsonPath('data.mailbox.status', 'OK');
        $this->assertContains('inbox', array_column($res->json('data.result.folders'), 'kind'));
        $this->assertContains('IDLE', MailHost::query()->find($hostId)->imap_capabilities);
    }

    public function test_the_admin_sets_one_account_a_person(): void
    {
        $hostId = $this->as($this->admin)->postJson('/api/v1/erp/mail-servers', $this->server())->json('data.id');
        $rafiq = TenantFixture::user($this->delta, 'MERCHANDISING_HEAD', 'rafiq@delta.test');
        $nadia = TenantFixture::user($this->delta, 'MERCHANDISER', 'nadia@delta.test');
        $outsider = TenantFixture::user(TenantFixture::company('Other Ltd', 'OTL'), 'COMPANY_OWNER', 'boss@other.test');
        TenantFixture::actingAsTenant($this->delta);
        $set = fn (array $over) => $this->as($this->admin)->postJson('/api/v1/erp/mail-mailboxes', $over + ['mail_host_id' => $hostId, 'email' => 'rafiq@norbangroup.com']);

        // Whose it is must be said, and be someone here.
        $set([])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $set(['user_id' => $outsider->id])->assertUnprocessable()->assertJsonValidationErrors('user_id');

        $this->as($rafiq)->getJson('/api/v1/mail/workspace')->assertForbidden();
        $row = $set(['user_id' => $rafiq->id])->assertCreated()->assertJsonPath('data.user_name', $rafiq->name)->assertJsonPath('data.display_name', $rafiq->name)->json('data');
        $this->as($rafiq)->getJson('/api/v1/mail/workspace')->assertOk()->assertJsonPath('data.mailboxes.0.email', 'rafiq@norbangroup.com')->assertJsonCount(1, 'data.mailboxes');

        // One person, one account; one account, one person.
        $set(['user_id' => $rafiq->id, 'email' => 'second@norbangroup.com'])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $set(['user_id' => $nadia->id])->assertUnprocessable()->assertJsonValidationErrors('email');
        $people = collect($this->as($this->admin)->getJson('/api/v1/mail/options')->assertOk()->json('data.users'));
        $this->assertSame([$row['id'], null], [$people->firstWhere('id', $rafiq->id)['account_id'], $people->firstWhere('id', $nadia->id)['account_id']]);

        // Handed to another person: theirs now, the last one's Mail is closed, and how it was sorted is not passed on.
        $level = $this->as($rafiq)->postJson('/api/v1/mail/levels', ['name' => 'Private'])->assertCreated()->json('data.id');
        DB::table('mail_level_messages')->insert(['id' => strtolower((string) Str::ulid()), 'company_id' => $this->delta->id, 'mail_level_id' => $level, 'mail_account_id' => $row['id'], 'message_key' => '<a@b>']);
        $this->as($this->admin)->patchJson("/api/v1/erp/mail-mailboxes/{$row['id']}", ['user_id' => $nadia->id])->assertOk()->assertJsonPath('data.user_name', $nadia->name);
        $this->as($rafiq)->getJson('/api/v1/mail/workspace')->assertForbidden();
        $this->as($nadia)->getJson('/api/v1/mail/workspace')->assertOk()->assertJsonCount(0, 'data.levels');
        $this->assertSame(0, DB::table('mail_level_messages')->count());

        // Setup is the admin's alone.
        $this->as($nadia)->getJson('/api/v1/erp/mail-mailboxes')->assertForbidden();
        $this->as($nadia)->getJson('/api/v1/mail/options')->assertForbidden();
    }

    public function test_many_people_s_accounts_are_set_at_once(): void
    {
        $hostId = $this->as($this->admin)->postJson('/api/v1/erp/mail-servers', $this->server())->json('data.id');
        $shawon = TenantFixture::user($this->delta, 'MERCHANDISER', 'shawon.mis@norbangroup.com');
        $rafiq = TenantFixture::user($this->delta, 'MERCHANDISER', 'rafiq@delta.test');
        $nadia = TenantFixture::user($this->delta, 'MERCHANDISER', 'nadia@delta.test');
        $coded = TenantFixture::user($this->delta, 'MERCHANDISER', 'coded@delta.test');
        $rafiq->forceFill(['name' => 'Rafiq Hasan'])->save();
        $nadia->forceFill(['name' => 'Same Name'])->save();
        TenantFixture::user($this->delta, 'MERCHANDISER', 'nadia2@delta.test')->forceFill(['name' => 'Same Name'])->save();
        $coded->forceFill(['employee_code' => 'EMP-0214'])->save();
        TenantFixture::actingAsTenant($this->delta);

        // By the same address, by name, by employee code, by sign-in email; what cannot be placed is listed back.
        $lines = "shawon.mis@norbangroup.com\n\nrafiq@norbangroup.com\tRafiq Hasan\ncoded@norbangroup.com; emp-0214\nnot an address\nSHAWON.mis@norbangroup.com\n"
            ."ghost@norbangroup.com, Nobody Here\nsame@norbangroup.com, Same Name\nsecond@norbangroup.com, rafiq@delta.test\nnadia@norbangroup.com, nadia@delta.test\n";
        $res = $this->as($this->admin)->postJson('/api/v1/mail/mailboxes/bulk', ['mail_host_id' => $hostId, 'lines' => $lines])->assertOk();
        $this->assertSame(['shawon.mis@norbangroup.com', 'rafiq@norbangroup.com', 'coded@norbangroup.com', 'nadia@norbangroup.com'], array_column($res->json('data.created'), 'email'));
        $this->assertSame(['NOT_AN_ADDRESS', 'ALREADY_THERE', 'NO_PERSON', 'SAME_NAME', 'HAS_ONE'], array_column($res->json('data.skipped'), 'reason'));

        $box = MailAccount::query()->where('user_id', $rafiq->id)->sole();
        $this->assertSame(['rafiq', 'Rafiq Hasan'], [$box->login, $box->display_name]);
        $this->as($shawon)->getJson('/api/v1/mail/workspace')->assertOk()->assertJsonPath('data.mailboxes.0.email', 'shawon.mis@norbangroup.com');
    }

    public function test_setup_is_closed_while_the_module_is_off(): void
    {
        DB::table('company_modules')->where('company_id', $this->delta->id)->where('module_code', 'MAIL')->update(['enabled' => false]);
        LicensedModules::forget();
        $this->as($this->admin)->getJson('/api/v1/erp/mail-servers')->assertForbidden();
        $this->as($this->admin)->getJson('/api/v1/mail/options')->assertForbidden();
    }

    /** @param array<string, mixed> $over */
    private function server(array $over = []): array
    {
        return $over + [
            'name' => 'Norban', 'imap_host' => 'mail.norbangroup.com', 'imap_port' => 993, 'imap_encryption' => 'ssl',
            'smtp_host' => 'mail.norbangroup.com', 'smtp_port' => 587, 'smtp_encryption' => 'starttls',
            'auth_mode' => 'MASTER', 'master_user' => 'dovecot-admin', 'master_password' => 'dovecot-master-secret',
        ];
    }

    /** GreenMail's IMAPS certificate fingerprint, or the test is skipped. */
    private function greenMail(): string
    {
        $context = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false]]);
        $socket = @stream_socket_client('ssl://mailtest:3993', $no, $text, 3, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            $this->markTestSkipped('GreenMail is not running: docker compose --profile mail up -d mailtest');
        }
        $fingerprint = (string) openssl_x509_fingerprint(stream_context_get_params($socket)['options']['ssl']['peer_certificate'], 'sha256');
        fclose($socket);

        return $fingerprint;
    }

    private function as(User $user): static
    {
        $this->flushHeaders();

        return $this->withToken(app(IssueApiToken::class)->forUser($user, $this->delta->id, 'Test token')['plain']);
    }
}
