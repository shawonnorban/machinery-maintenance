<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Modules\AiImport\Models\IntakeFile;
use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\MailService;
use App\Modules\Identity\Models\User;
use App\Modules\Mail\Imap\ImapConnection;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailboxFolder;
use App\Modules\Mail\Models\MailHost;
use App\Modules\Mail\Models\MailLink;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Mail\Support\MailServer;
use App\Modules\Mail\Sync\MessageStore;
use App\Modules\Merchandise\Models\Buyer;
use App\Modules\OrderSummary\Models\OsOrder;
use App\Modules\OrderSummary\Support\MailDigest;
use App\Modules\OrderSummary\Support\OrderEditDigestMail;
use App\Modules\Platform\Support\LicensedModules;
use App\Modules\Tenancy\Models\Company;
use App\Shared\Files\Models\FileAttachment;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\TenantFixture;
use Tests\TestCase;

/**
 * Mail step 6 (AnnotechERP 40), the mail and the rest of the ERP, against
 * GreenMail: a mail joined to an Order Summary job and a buyer — found
 * through the record picker, shown with their cards, kept when the mail
 * changes folder, and listing the mails joined to a record; nobody joins to
 * what they may not see. "AI Import" puts the whole mail (an .eml with its
 * attachment) into the intake once, with the buyer it is joined to. A Mail
 * Service set to a company mailbox sends the ERP's own mail from that
 * mailbox and leaves the copy in its Sent. Skips when GreenMail is not up.
 */
class MailErpLinksTest extends TestCase
{
    use RefreshDatabase;

    private Company $delta;

    private User $owner;

    private string $fingerprint;

    private MailHost $host;

    private MailAccount $box;

    private string $ca;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fingerprint = $this->greenMail();
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);
        LicensedModules::forget();
        $this->delta = TenantFixture::company('Norban Group', 'DAL');
        TenantFixture::factory($this->delta, 'Norban Comtex Ltd', 'NCL');
        TenantFixture::actingAsTenant($this->delta);
        DB::table('company_modules')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->delta->id, 'module_code' => 'MAIL', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        LicensedModules::forget();
        $this->owner = TenantFixture::user($this->delta, 'COMPANY_OWNER', 'owner@delta.test');
        TenantFixture::actingAsTenant($this->delta);

        $this->host = MailHost::query()->create(['company_id' => $this->delta->id, 'name' => 'GreenMail', 'imap_host' => 'mailtest', 'imap_port' => 3993, 'imap_encryption' => 'ssl',
            'smtp_host' => 'mailtest', 'smtp_port' => 3465, 'smtp_encryption' => 'ssl', 'auth_mode' => 'MAILBOX',
            'imap_fingerprint' => $this->fingerprint, 'smtp_fingerprint' => $this->fingerprint]);
        $this->box = $this->mailbox('merch', $this->owner);
        $imap = $this->imap($this->box->email);
        $imap->command('CREATE "Sent"');
        $imap->command('CREATE "Archive"');
        $imap->close();

        $this->ca = Buyer::query()->create(['company_id' => $this->delta->id, 'code' => 'CA', 'name' => 'C&A Europe', 'short_name' => 'C&A', 'pi_address' => 'EU', 'registered_from' => '2026-01-01', 'active' => true])->id;
        OsOrder::query()->create(['serial_no' => 1, 'buyer_id' => $this->ca, 'version' => 1, 'values' => [
            'factory' => 'NCL', 'buyer' => 'C&A', 'style_number_name' => ['2261582 Basic Tee'], 'job_no' => ['26NCL00415'], 'po_number' => ['PO-1'], 'quantity_pcs' => 2000,
        ]]);
    }

    public function test_a_mail_is_joined_to_an_order_and_a_buyer_and_keeps_the_links_when_it_moves(): void
    {
        $m = $this->arrive("Subject: Basic Tee shade\r\nMessage-ID: <shade@ca.test>\r\n\r\nShade B for 26NCL00415.\r\n", 'Basic Tee shade');

        $ws = $this->as()->getJson('/api/v1/mail/workspace')->assertOk();
        $this->assertContains('os', $ws->json('data.link_types'));
        $this->assertContains('buyer', $ws->json('data.link_types'));

        // The picker finds the job and the buyer.
        $found = $this->as()->getJson('/api/v1/mail/records?type=os&q=26NCL004')->assertOk();
        $this->assertSame('26NCL00415', $found->json('data.results.0.ref'));
        $this->assertSame('CA', $this->as()->getJson('/api/v1/mail/records?type=buyer&q=c%26a')->assertOk()->json('data.results.0.ref'));

        $this->as()->postJson("/api/v1/mail/messages/{$m->id}/links", ['type' => 'os', 'ref' => '26NCL00415'])->assertOk();
        $links = $this->as()->postJson("/api/v1/mail/messages/{$m->id}/links", ['type' => 'buyer', 'ref' => 'CA'])->assertOk()->json('data.links');
        $this->assertSame(['os', 'buyer'], array_column($links, 'type'));
        $this->assertSame('#26NCL00415', $links[0]['card']['token']);
        $this->assertStringContainsString('/order-summary/list', $links[0]['card']['url']);
        $this->assertSame('C&A', $links[1]['card']['token']);
        // Twice is still once; a record that is not there is refused.
        $this->as()->postJson("/api/v1/mail/messages/{$m->id}/links", ['type' => 'os', 'ref' => '26NCL00415'])->assertOk();
        $this->assertSame(2, MailLink::query()->count());
        $this->as()->postJson("/api/v1/mail/messages/{$m->id}/links", ['type' => 'os', 'ref' => '26NCL99999'])->assertUnprocessable();
        $this->as()->postJson("/api/v1/mail/messages/{$m->id}/links", ['type' => 'ai', 'ref' => 'x'])->assertUnprocessable();

        // Moved to another folder (a new row, a new UID on the server): the links stay with the mail.
        $archive = MailboxFolder::query()->where('mail_account_id', $this->box->id)->where('path', 'Archive')->firstOrFail();
        $m->forceFill(['mail_folder_id' => $archive->id, 'uid' => 77])->save();
        $this->assertCount(2, $this->as()->getJson("/api/v1/mail/messages/{$m->id}")->assertOk()->json('data.links'));

        // The mails joined to the job, from every folder.
        $this->arrive("Subject: Unrelated\r\nMessage-ID: <other@ca.test>\r\n\r\nHello.\r\n", 'Unrelated');
        $rows = $this->as()->getJson('/api/v1/mail/messages?link=os:26NCL00415')->assertOk()->json('data.rows');
        $this->assertSame(['Basic Tee shade'], array_column($rows, 'subject'));

        // Taking a link away.
        $buyer = collect($links)->firstWhere('type', 'buyer')['id'];
        $left = $this->as()->deleteJson("/api/v1/mail/messages/{$m->id}/links/{$buyer}")->assertOk()->json('data.links');
        $this->assertSame(['os'], array_column($left, 'type'));
    }

    public function test_nobody_joins_a_mail_to_what_they_may_not_see_or_reaches_another_s_mail(): void
    {
        $m = $this->arrive("Subject: Private\r\nMessage-ID: <p@ca.test>\r\n\r\nx\r\n", 'Private');
        $keeper = TenantFixture::user($this->delta, 'STOREKEEPER', 'keeper@delta.test');
        TenantFixture::actingAsTenant($this->delta);

        // No mail account: no Mail at all. With their own: another's mail is not there for them.
        $this->as($keeper)->postJson("/api/v1/mail/messages/{$m->id}/links", ['type' => 'buyer', 'ref' => 'CA'])->assertForbidden();
        $this->mailbox('keeper', $keeper);
        $this->as($keeper)->postJson("/api/v1/mail/messages/{$m->id}/links", ['type' => 'buyer', 'ref' => 'CA'])->assertNotFound();

        // In their own mail, still no kind of record to join to, and no AI Import.
        $this->box->forceFill(['user_id' => null])->save();
        MailAccount::query()->where('user_id', $keeper->id)->update(['user_id' => null]);
        $this->box->forceFill(['user_id' => $keeper->id])->save();
        $this->assertSame([], $this->as($keeper)->getJson('/api/v1/mail/records?q=26NCL')->assertOk()->json('data.results'));
        $this->as($keeper)->postJson("/api/v1/mail/messages/{$m->id}/links", ['type' => 'os', 'ref' => '26NCL00415'])->assertUnprocessable();
        $this->as($keeper)->postJson("/api/v1/mail/messages/{$m->id}/ai-import")->assertStatus(403);
    }

    public function test_ai_import_puts_the_whole_mail_into_the_intake_once_with_its_buyer(): void
    {
        $boundary = 'b-'.Str::random(8);
        $m = $this->arrive("Subject: PO 777 from C&A\r\nMessage-ID: <po777@ca.test>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n\r\n"
            ."--{$boundary}\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nPlease find PO 777 attached.\r\n"
            ."--{$boundary}\r\nContent-Type: text/csv; name=\"po777.csv\"\r\nContent-Disposition: attachment; filename=\"po777.csv\"\r\n\r\nstyle,qty\r\n2261582,2000\r\n"
            ."--{$boundary}--\r\n", 'PO 777 from C&A');
        $this->as()->postJson("/api/v1/mail/messages/{$m->id}/links", ['type' => 'os', 'ref' => '26NCL00415'])->assertOk();

        $out = $this->as()->postJson("/api/v1/mail/messages/{$m->id}/ai-import")->assertOk()->json('data');
        $this->assertTrue($out['created']);
        $row = IntakeFile::query()->findOrFail($out['id']);
        $this->assertSame('EMAIL', $row->arrived_by);
        $this->assertSame('QUEUED', $row->stage);
        $this->assertSame($this->ca, $row->buyer_id); // from the order the mail is joined to

        // The intake holds the whole mail: headers, body and the attachment.
        $file = FileAttachment::query()->where('attachable_type', 'ai_intake_file')->sole();
        $this->assertSame("/api/files/{$file->id}/download", $row->file);
        $this->assertStringEndsWith('.eml', $file->original_name);
        $raw = Storage::disk('local')->get($file->path);
        $this->assertStringContainsString('Subject: PO 777 from C&A', $raw);
        $this->assertStringContainsString('2261582,2000', $raw);

        // Once: the second click shows the same row; the mail carries its AI Import link.
        $again = $this->as()->postJson("/api/v1/mail/messages/{$m->id}/ai-import")->assertOk()->json('data');
        $this->assertFalse($again['created']);
        $this->assertSame($row->id, $again['id']);
        $this->assertSame(1, IntakeFile::query()->count());
        $ai = collect($again['links'])->firstWhere('type', 'ai');
        $this->assertSame('QUEUED', $ai['card']['status']);
        // The AI Import link is made only by AI Import, and stays.
        $this->as()->deleteJson("/api/v1/mail/messages/{$m->id}/links/{$ai['id']}")->assertOk();
        $this->assertSame(1, MailLink::query()->where('type', 'ai')->count());
    }

    public function test_a_mail_service_through_a_company_mailbox_sends_from_it_and_keeps_the_copy_in_sent(): void
    {
        $this->as()->getJson('/api/v1/mail/workspace')->assertOk(); // its folders known (Sent)
        $this->as()->postJson('/api/v1/mail/refresh')->assertOk();

        $id = $this->as()->postJson('/api/v1/erp/mail-services', [
            'service_name' => 'OsDayMail', 'send_via' => 'MAILBOX', 'mail_account_id' => $this->box->id, 'from_name' => 'Norban ERP',
        ])->assertCreated()->json('data.id');
        $service = MailService::query()->findOrFail($id);
        $this->assertSame($this->box->email, $service->from_address);
        $this->assertSame('mailtest', $service->smtp_host);

        $buyer = 'md-'.strtolower(Str::random(8)).'@test.local';
        MailDigest::mailer($service)->to($buyer)->send(new OrderEditDigestMail('<p>Quantity 1,800 → 2,000</p>', $service, 1, 'Order Summary edits'));

        $received = $this->fetchRaw($buyer, 'INBOX');
        $this->assertStringContainsString('Subject: Order Summary edits', $received);
        $this->assertMatchesRegularExpression('/From: Norban ERP <'.preg_quote($this->box->email, '/').'>/', $received);
        $this->assertStringContainsString('Subject: Order Summary edits', $this->fetchRaw($this->box->email, 'Sent'));

        // Back to its own relay: the mailbox is let go.
        $this->as()->patchJson("/api/v1/erp/mail-services/{$id}", ['send_via' => 'SMTP', 'smtp_host' => 'smtp.example.com', 'port' => 587, 'smtp_username' => 'erp',
            'password_env' => 'SMTP_PASSWORD', 'encryption' => 'STARTTLS', 'from_address' => 'erp@example.com'])->assertOk();
        $this->assertNull($service->fresh()->mail_account_id);
        // A mailbox of another company, or none, is refused.
        $this->as()->postJson('/api/v1/erp/mail-services', ['service_name' => 'Bad', 'send_via' => 'MAILBOX', 'from_name' => 'x'])->assertUnprocessable();
    }

    // ---- helpers ---------------------------------------------------------

    private function arrive(string $message, string $subject): MailMessage
    {
        $this->deliver($this->box->email, "From: Rafiq <rafiq@ca.test>\r\nTo: {$this->box->email}\r\n".$message);
        $this->as()->postJson('/api/v1/mail/refresh')->assertOk();

        return MailMessage::query()->where('subject', $subject)->firstOrFail();
    }

    private function mailbox(string $name, User $user): MailAccount
    {
        $email = $name.'-'.strtolower(Str::random(8)).'@test.local';
        $box = MailAccount::query()->create(['company_id' => $this->delta->id, 'mail_host_id' => $this->host->id, 'email' => $email, 'login' => $email, 'password' => 'any',
            'display_name' => 'Merchandising']);
        $box->forceFill(['user_id' => $user->id])->save();

        return $box;
    }

    private function fetchRaw(string $user, string $folder): string
    {
        $imap = $this->imap($user);
        $imap->command('EXAMINE "'.$folder.'"');
        $raw = '';
        foreach ($imap->command('UID FETCH 1:* (UID BODY.PEEK[])') as $values) {
            $raw .= (string) (MessageStore::fetchData($values)['BODY[]'] ?? '');
        }
        $imap->close();

        return $raw;
    }

    private function deliver(string $to, string $message): void
    {
        $smtp = @fsockopen('mailtest', 3025, $no, $text, 5);
        $this->assertNotFalse($smtp);
        stream_set_timeout($smtp, 5);
        $expect = function () use ($smtp): void {
            for ($i = 0; $i < 20 && ($line = fgets($smtp)) !== false; $i++) {
                if (preg_match('/^\d{3} /', $line)) {
                    return;
                }
            }
        };
        $expect();
        foreach (['HELO test.local', 'MAIL FROM:<sender@x.test>', "RCPT TO:<{$to}>", 'DATA'] as $line) {
            fwrite($smtp, $line."\r\n");
            $expect();
        }
        fwrite($smtp, $message."\r\n.\r\n");
        $expect();
        fwrite($smtp, "QUIT\r\n");
        fclose($smtp);
        usleep(200000);
    }

    private function imap(string $user): ImapConnection
    {
        $imap = new ImapConnection;
        $imap->open(new MailServer('imap', 'mailtest', 3993, 'ssl', $user, 'any', $this->fingerprint, 10));

        return $imap;
    }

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

    private function as(?User $user = null): static
    {
        $this->flushHeaders();

        return $this->withToken(app(IssueApiToken::class)->forUser($user ?? $this->owner, $this->delta->id, 'Test token')['plain']);
    }
}
