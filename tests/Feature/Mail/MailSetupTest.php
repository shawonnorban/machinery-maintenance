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
 * Mailboxes: the login is the part before "@", no mailbox password is kept
 * under a master user, a login test through the master user, who may use a
 * mailbox and send from it, 300+ added at once from pasted lines, and the
 * caller's own mailboxes. All of it admin only, and off with the module.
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

        // Never an unencrypted connection.
        $this->as($this->admin)->patchJson("/api/v1/erp/mail-servers/{$row['id']}", ['imap_encryption' => 'none'])
            ->assertUnprocessable()->assertJsonValidationErrors('imap_encryption');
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
        $box = $this->as($this->admin)->postJson('/api/v1/erp/mail-mailboxes', ['mail_host_id' => $hostId, 'email' => 'Shawon.MIS@norbangroup.com', 'password' => 'ignored'])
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

    public function test_people_are_given_a_mailbox_and_see_only_theirs(): void
    {
        $hostId = $this->as($this->admin)->postJson('/api/v1/erp/mail-servers', $this->server())->json('data.id');
        $merch = $this->as($this->admin)->postJson('/api/v1/erp/mail-mailboxes', ['mail_host_id' => $hostId, 'email' => 'merchandising@norbangroup.com', 'display_name' => 'Merchandising'])->json('data.id');
        $this->as($this->admin)->postJson('/api/v1/erp/mail-mailboxes', ['mail_host_id' => $hostId, 'email' => 'accounts@norbangroup.com'])->assertCreated();

        $rafiq = TenantFixture::user($this->delta, 'MERCHANDISING_HEAD', 'rafiq@delta.test');
        $nadia = TenantFixture::user($this->delta, 'MERCHANDISER', 'nadia@delta.test');
        $outsider = TenantFixture::user(TenantFixture::company('Other Ltd', 'OTL'), 'COMPANY_OWNER', 'boss@other.test');
        TenantFixture::actingAsTenant($this->delta);

        $this->as($this->admin)->putJson("/api/v1/mail/mailboxes/{$merch}/users", ['users' => [['user_id' => $outsider->id]]])
            ->assertUnprocessable()->assertJsonValidationErrors('users.0.user_id');
        $this->as($this->admin)->putJson("/api/v1/mail/mailboxes/{$merch}/users", ['users' => [['user_id' => $rafiq->id, 'can_send' => true], ['user_id' => $nadia->id, 'can_send' => false]]])
            ->assertOk()->assertJsonPath('data.user_count', 2);

        $this->as($rafiq)->getJson('/api/v1/mail/my-mailboxes')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'merchandising@norbangroup.com')->assertJsonPath('data.0.can_send', true);
        $this->as($nadia)->getJson('/api/v1/mail/my-mailboxes')->assertOk()->assertJsonPath('data.0.can_send', false);

        // The list replaces the old one.
        $this->as($this->admin)->putJson("/api/v1/mail/mailboxes/{$merch}/users", ['users' => [['user_id' => $nadia->id]]])->assertOk()->assertJsonPath('data.user_count', 1);
        $this->as($rafiq)->getJson('/api/v1/mail/my-mailboxes')->assertOk()->assertJsonCount(0, 'data');

        // Setup is the admin's alone.
        $this->as($rafiq)->getJson('/api/v1/erp/mail-mailboxes')->assertForbidden();
        $this->as($rafiq)->getJson('/api/v1/mail/options')->assertForbidden();
        $this->as($rafiq)->putJson("/api/v1/mail/mailboxes/{$merch}/users", ['users' => []])->assertForbidden();
    }

    public function test_many_mailboxes_come_in_at_once_and_go_to_their_people(): void
    {
        $hostId = $this->as($this->admin)->postJson('/api/v1/erp/mail-servers', $this->server())->json('data.id');
        $shawon = TenantFixture::user($this->delta, 'MERCHANDISER', 'shawon.mis@norbangroup.com');
        TenantFixture::actingAsTenant($this->delta);
        $this->as($this->admin)->postJson('/api/v1/erp/mail-mailboxes', ['mail_host_id' => $hostId, 'email' => 'hr@norbangroup.com'])->assertCreated();

        $lines = "shawon.mis@norbangroup.com, Shawon (MIS)\n\nmerchandising@norbangroup.com\tMerchandising\nHR@norbangroup.com\nnot an address\n";
        $res = $this->as($this->admin)->postJson('/api/v1/mail/mailboxes/bulk', ['mail_host_id' => $hostId, 'lines' => $lines, 'assign_same_email' => true])->assertOk();
        $this->assertSame(['shawon.mis@norbangroup.com', 'merchandising@norbangroup.com'], array_column($res->json('data.created'), 'email'));
        $this->assertSame([true, false], array_column($res->json('data.created'), 'assigned'));
        $this->assertSame(['ALREADY_THERE', 'NOT_AN_ADDRESS'], array_column($res->json('data.skipped'), 'reason'));

        $box = MailAccount::query()->where('email', 'merchandising@norbangroup.com')->first();
        $this->assertSame(['merchandising', 'Merchandising'], [$box->login, $box->display_name]);
        $this->as($shawon)->getJson('/api/v1/mail/my-mailboxes')->assertOk()->assertJsonPath('data.0.email', 'shawon.mis@norbangroup.com');
    }

    public function test_setup_is_closed_while_the_module_is_off(): void
    {
        DB::table('company_modules')->where('company_id', $this->delta->id)->where('module_code', 'MAIL')->update(['enabled' => false]);
        LicensedModules::forget();
        $this->as($this->admin)->getJson('/api/v1/erp/mail-servers')->assertForbidden();
        $this->as($this->admin)->getJson('/api/v1/mail/my-mailboxes')->assertForbidden();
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
