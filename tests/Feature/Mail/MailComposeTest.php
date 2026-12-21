<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Mail\Events\MailEvent;
use App\Modules\Mail\Imap\ImapConnection;
use App\Modules\Mail\Jobs\SendMail;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailboxFolder;
use App\Modules\Mail\Models\MailHost;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Mail\Models\MailOutgoing;
use App\Modules\Mail\Models\MailSharedFile;
use App\Modules\Mail\Support\MailServer;
use App\Modules\Mail\Sync\MessageStore;
use App\Modules\Platform\Support\LicensedModules;
use App\Modules\Tenancy\Models\Company;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\TenantFixture;
use Tests\TestCase;

/**
 * Mail step 4 (AnnotechERP 40) against GreenMail's SMTP and IMAP: a reply
 * reaches its recipient threaded (In-Reply-To), with the company's name under
 * it; its copy lands in the server's Sent and the original is marked
 * answered; Reply All leaves one's own address out; a file past the limit
 * goes as a signed 30-day link; drafts are one's own; a failing send is tried
 * again and then FAILED with its reason; signatures, address book and
 * suggestions. Skips when GreenMail is not up.
 */
class MailComposeTest extends TestCase
{
    use RefreshDatabase;

    private Company $delta;

    private User $rafiq;

    private string $fingerprint;

    private MailHost $host;

    private MailAccount $box;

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
        $this->rafiq = TenantFixture::user($this->delta, 'MERCHANDISING_HEAD', 'rafiq@delta.test');
        TenantFixture::actingAsTenant($this->delta);

        $this->host = MailHost::query()->create(['company_id' => $this->delta->id, 'name' => 'GreenMail', 'imap_host' => 'mailtest', 'imap_port' => 3993, 'imap_encryption' => 'ssl',
            'smtp_host' => 'mailtest', 'smtp_port' => 3465, 'smtp_encryption' => 'ssl', 'auth_mode' => 'MAILBOX',
            'imap_fingerprint' => $this->fingerprint, 'smtp_fingerprint' => $this->fingerprint]);
        $this->box = $this->mailbox('merch');
        $this->box->forceFill(['user_id' => $this->rafiq->id])->save();
        $imap = $this->imap($this->box->email);
        $imap->command('CREATE "Sent"');
        $imap->close();
    }

    public function test_a_reply_reaches_its_recipient_threaded_and_leaves_its_copy_in_sent(): void
    {
        $buyer = 'buyer-'.strtolower(Str::random(8)).'@test.local';
        $this->deliver($this->box->email, "From: Rafiq Hasan <{$buyer}>\r\nTo: {$this->box->email}, Other <other@x.test>\r\nCc: cc@x.test\r\n"
            ."Subject: PO 4512 revised\r\nMessage-ID: <po4512@buyer.test>\r\n\r\nPlease confirm.\r\n");
        $this->as()->postJson('/api/v1/mail/refresh')->assertOk();
        $original = MailMessage::query()->where('subject', 'PO 4512 revised')->firstOrFail();

        // Reply All: the sender and the other people, never one's own address.
        $all = $this->as()->getJson("/api/v1/mail/compose?mode=REPLY_ALL&message={$original->id}")->assertOk();
        $this->assertSame([$buyer, 'other@x.test'], array_column($all->json('data.to'), 'email'));
        $this->assertSame(['cc@x.test'], array_column($all->json('data.cc'), 'email'));
        $this->assertSame('RE: PO 4512 revised', $all->json('data.subject'));

        $start = $this->as()->getJson("/api/v1/mail/compose?mode=REPLY&message={$original->id}")->assertOk()->json('data');
        $this->assertSame([$buyer], array_column($start['to'], 'email'));
        $this->assertStringContainsString('Please confirm.', $start['quote_html']);

        $sent = $this->as()->postJson('/api/v1/mail/outgoing/send', [
            'mail_account_id' => $this->box->id, 'mode' => 'REPLY', 'source_message_id' => $original->id, 'to' => $start['to'],
            'subject' => $start['subject'], 'html' => '<p>Confirmed, <b>21,600 pcs</b>.</p><script>alert(1)</script>'.$start['quote_html'],
            'in_reply_to' => $start['in_reply_to'], 'references' => $start['references'],
        ])->assertOk()->json('data');
        $this->assertSame('SENT', MailOutgoing::query()->find($sent['id'])->status);

        // At the buyer's: threaded, cleaned, with the company's name under it.
        $raw = $this->fetchRaw($buyer, 'INBOX');
        $this->assertStringContainsString('Subject: RE: PO 4512 revised', $raw);
        $this->assertMatchesRegularExpression('/In-Reply-To: <po4512@buyer\.test>/', $raw);
        $this->assertStringContainsString('Norban Group', quoted_printable_decode($raw));
        $this->assertStringNotContainsString('alert(1)', quoted_printable_decode($raw));

        // Its copy in the server's Sent (Outlook sees it too); the original marked answered there and here.
        $this->assertStringContainsString('Subject: RE: PO 4512 revised', $this->fetchRaw($this->box->email, 'Sent'));
        $this->assertTrue($original->fresh()->is_answered);
        $imap = $this->imap($this->box->email);
        $imap->command('EXAMINE "INBOX"');
        $flags = MessageStore::fetchData($imap->command('UID FETCH 1 (UID FLAGS)')[0]);
        $imap->close();
        $this->assertContains('\\answered', array_map('strtolower', $flags['FLAGS']));
    }

    public function test_a_reply_written_offline_takes_its_thread_headers_from_the_mail_answered(): void
    {
        $this->deliver($this->box->email, "From: Rafiq Hasan <rafiq@buyer.test>\r\nTo: {$this->box->email}\r\n"
            ."Subject: Lab dip shade\r\nMessage-ID: <labdip@buyer.test>\r\nReferences: <first@buyer.test>\r\n\r\nShade B please.\r\n");
        $this->as()->postJson('/api/v1/mail/refresh')->assertOk();
        $original = MailMessage::query()->where('subject', 'Lab dip shade')->firstOrFail();

        // Started in the browser (no server start): no In-Reply-To or References sent.
        $id = $this->as()->postJson('/api/v1/mail/outgoing', [
            'mail_account_id' => $this->box->id, 'mode' => 'REPLY', 'source_message_id' => $original->id,
            'to' => [['email' => 'rafiq@buyer.test']], 'subject' => 'RE: Lab dip shade', 'html' => '<p>Shade B, noted.</p>',
        ])->assertOk()->json('data.id');

        $draft = MailOutgoing::query()->findOrFail($id);
        $this->assertSame($original->message_id, $draft->in_reply_to);
        $this->assertStringEndsWith($original->message_id, (string) $draft->references);

        // A forward stays out of the thread.
        $fw = $this->as()->postJson('/api/v1/mail/outgoing', [
            'mail_account_id' => $this->box->id, 'mode' => 'FORWARD', 'source_message_id' => $original->id, 'to' => [], 'subject' => 'FW: Lab dip shade',
        ])->assertOk()->json('data.id');
        $this->assertNull(MailOutgoing::query()->findOrFail($fw)->in_reply_to);
    }

    public function test_a_file_past_the_limit_goes_as_a_signed_link(): void
    {
        $this->host->forceFill(['link_over_mb' => 1])->save();
        $to = 'big-'.strtolower(Str::random(8)).'@test.local';
        $small = $this->as()->post('/api/v1/mail/uploads', ['file' => UploadedFile::fake()->createWithContent('PO.pdf', '%PDF-1.4 small')])->assertCreated()->json('data.id');
        $big = $this->as()->post('/api/v1/mail/uploads', ['file' => UploadedFile::fake()->create('tech pack.zip', 2048)])->assertCreated()->json('data.id');

        $this->as()->postJson('/api/v1/mail/outgoing/send', [
            'mail_account_id' => $this->box->id, 'mode' => 'NEW', 'to' => [['name' => 'Buyer', 'email' => $to]], 'subject' => 'Tech pack',
            'html' => '<p>Here it is.</p>', 'upload_ids' => [$small, $big],
        ])->assertOk();

        $raw = $this->fetchRaw($to, 'INBOX');
        $this->assertStringContainsString('filename=PO.pdf', str_replace('"', '', $raw)); // the small one attached
        $this->assertStringNotContainsString('tech pack.zip"', $raw);
        $shared = MailSharedFile::query()->sole();
        $this->assertSame(['tech pack.zip', 2048 * 1024], [$shared->filename, $shared->size]);
        preg_match('#https?://[^"\s<>]*/api/v1/public/mail/shared/'.$shared->id.'\?[^"\s<>]+#', quoted_printable_decode($raw), $m);
        $this->assertNotEmpty($m, 'the mail carries the link');

        $url = html_entity_decode($m[0]);
        $path = parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
        $this->flushHeaders();
        $this->get($path)->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
        $this->assertSame(1, $shared->fresh()->downloads);
        $this->get(preg_replace('/signature=[0-9a-f]+/', 'signature=00', $path))->assertForbidden();
    }

    public function test_drafts_are_ones_own_and_nobody_sends_from_another_s_account(): void
    {
        $draft = $this->as()->postJson('/api/v1/mail/outgoing', ['mail_account_id' => $this->box->id, 'mode' => 'NEW', 'subject' => 'Half written', 'to' => []])
            ->assertOk()->assertJsonPath('data.status', 'DRAFT')->json('data.id');
        $this->as()->postJson('/api/v1/mail/outgoing', ['id' => $draft, 'mail_account_id' => $this->box->id, 'mode' => 'NEW', 'subject' => 'Written'])
            ->assertOk()->assertJsonPath('data.id', $draft);
        $this->assertSame(['Written'], array_column($this->as()->getJson('/api/v1/mail/outgoing?box=drafts')->json('data'), 'subject'));
        $this->assertSame(1, $this->as()->getJson('/api/v1/mail/workspace')->json('data.drafts'));

        // Send needs someone in To.
        $this->as()->postJson('/api/v1/mail/outgoing/send', ['id' => $draft, 'mail_account_id' => $this->box->id, 'mode' => 'NEW', 'to' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('to');

        $nadia = TenantFixture::user($this->delta, 'MERCHANDISER', 'nadia@delta.test');
        TenantFixture::actingAsTenant($this->delta);
        $this->as($nadia)->getJson('/api/v1/mail/compose?mode=NEW')->assertForbidden(); // no account, no Mail

        // With her own account: her own drafts, and only her own address to send from.
        $own = $this->mailbox('nadia');
        $own->forceFill(['user_id' => $nadia->id])->save();
        $this->as($nadia)->getJson("/api/v1/mail/outgoing/{$draft}")->assertNotFound();
        $this->assertSame([$own->email], array_column($this->as($nadia)->getJson('/api/v1/mail/compose?mode=NEW')->assertOk()->json('data.accounts'), 'email'));
        $this->as($nadia)->postJson('/api/v1/mail/outgoing/send', ['mail_account_id' => $this->box->id, 'mode' => 'NEW', 'to' => [['email' => 'a@b.test']]])
            ->assertUnprocessable()->assertJsonValidationErrors('mail_account_id');

        $this->as()->deleteJson("/api/v1/mail/outgoing/{$draft}")->assertOk();
        $this->assertSame(0, MailOutgoing::query()->count());
    }

    public function test_a_failing_send_is_tried_again_then_failed_with_its_reason(): void
    {
        Event::fake([MailEvent::class]);
        $this->host->forceFill(['smtp_host' => '127.0.0.1', 'smtp_port' => 1])->save();
        $id = $this->as()->postJson('/api/v1/mail/outgoing/send', ['mail_account_id' => $this->box->id, 'mode' => 'NEW', 'to' => [['email' => 'x@y.test']], 'subject' => 'Hello'])
            ->assertOk()->json('data.id');
        $out = MailOutgoing::query()->find($id);
        $this->assertSame(['QUEUED', 1], [$out->status, $out->attempts]);
        $this->assertNotNull($out->next_attempt_at);
        $this->assertNotNull($out->last_error);

        foreach ([2, 3] as $try) {
            app()->call([new SendMail($id, $this->delta->id), 'handle']);
            TenantFixture::actingAsTenant($this->delta);
        }
        $out->refresh();
        $this->assertSame(['FAILED', 3], [$out->status, $out->attempts]);
        Event::assertDispatched(MailEvent::class, fn (MailEvent $e): bool => $e->kind === 'failed' && $e->data['subject'] === 'Hello');
        $this->assertSame(['FAILED'], array_column($this->as()->getJson('/api/v1/mail/outgoing?box=outbox')->json('data'), 'status'));
    }

    public function test_signatures_address_book_and_suggestions_are_ones_own(): void
    {
        $this->as()->postJson('/api/v1/mail/signatures', ['name' => 'Short', 'html' => '<p>Rafiq<script>x()</script></p>', 'for_new' => true])->assertCreated();
        $this->as()->postJson('/api/v1/mail/signatures', ['name' => 'Full', 'html' => '<p>Rafiq Hasan<br>Merchandising</p>', 'for_new' => true, 'for_reply' => true])->assertCreated();
        $sigs = collect($this->as()->getJson('/api/v1/mail/signatures')->json('data'))->keyBy('name');
        $this->assertFalse($sigs['Short']['for_new']); // one signature for new mail
        $this->assertStringNotContainsString('script', $sigs['Short']['html']);
        $this->assertStringContainsString('Merchandising', $this->as()->getJson('/api/v1/mail/compose?mode=NEW')->json('data.signature_html'));

        $this->as()->postJson('/api/v1/mail/contacts', ['name' => 'Rafiq Hasan', 'email' => 'Rafiq@CA-buyer.example'])->assertCreated();
        $this->as()->postJson('/api/v1/mail/contacts', ['email' => 'rafiq@ca-buyer.example'])->assertUnprocessable();
        $this->deliver($this->box->email, "From: Sunrise Knit <lab@sunriseknit.example>\r\nTo: {$this->box->email}\r\nSubject: Lab dip\r\n\r\nx\r\n");
        $this->as()->postJson('/api/v1/mail/refresh')->assertOk();

        // One's own address book first, then the company's people (Rafiq himself here).
        $this->assertSame(['rafiq@ca-buyer.example', 'rafiq@delta.test'], array_column($this->as()->getJson('/api/v1/mail/suggest?q=rafiq')->json('data'), 'email'));
        $this->assertSame(['lab@sunriseknit.example'], array_column($this->as()->getJson('/api/v1/mail/suggest?q=sunrise')->json('data'), 'email'));
        $this->assertContains('rafiq@delta.test', array_column($this->as()->getJson('/api/v1/mail/suggest?q=delta.test')->json('data'), 'email'));
    }

    public function test_a_signature_with_a_logo_goes_as_an_inline_picture_and_the_sent_mail_shows_in_sent_items_at_once(): void
    {
        $this->as()->postJson('/api/v1/mail/refresh')->assertOk(); // the first sync makes the server's Sent folder
        // A logo bigger than the old 20,000-character limit, as the editor (mail-editor.jsx) puts it in.
        $image = imagecreatetruecolor(300, 120);
        for ($i = 0; $i < 20000; $i++) {
            imagesetpixel($image, random_int(0, 299), random_int(0, 119), random_int(0, 0xFFFFFF));
        }
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        $logo = 'data:image/png;base64,'.base64_encode($png);
        $this->assertGreaterThan(20000, strlen($logo));
        $html = '<p style="font-family:Georgia;font-size:14pt;color:#c00000"><b>Rafiq Hasan</b></p><p><img src="'.$logo.'" alt=""></p>';
        $this->as()->postJson('/api/v1/mail/signatures', ['name' => 'With logo', 'html' => $html, 'for_new' => true])->assertCreated();
        $start = $this->as()->getJson('/api/v1/mail/compose?mode=NEW')->assertOk()->json('data');
        $this->assertStringContainsString('font-family:Georgia', $start['signature_html']);
        $this->assertStringContainsString('data:image/png;base64,', $start['signature_html']);

        $buyer = 'buyer-'.strtolower(Str::random(8)).'@test.local';
        $this->as()->postJson('/api/v1/mail/outgoing/send', [
            'mail_account_id' => $this->box->id, 'mode' => 'NEW', 'to' => [['email' => $buyer]], 'subject' => 'Logo check',
            // The same picture twice (pasted again) goes once.
            'html' => '<p>Hello</p>'.$start['signature_html'].'<p><img src="'.$logo.'"></p>',
        ])->assertOk();

        // At the buyer's: the picture as an inline part the mail points at, no data: URI left.
        $raw = $this->fetchRaw($buyer, 'INBOX');
        $this->assertSame(1, substr_count($raw, 'Content-ID:'));
        $this->assertMatchesRegularExpression('/Content-Type: image\/png; name="?picture1\.png/', $raw);
        $this->assertStringNotContainsString('data:image', quoted_printable_decode($raw));
        $this->assertSame(2, substr_count(quoted_printable_decode($raw), 'src="cid:'));

        // Sent Items has it now, not at the next minute's sync (user, 2026-12-21).
        $sent = MailboxFolder::query()->where('mail_account_id', $this->box->id)->where('kind', 'sent')->firstOrFail();
        $this->assertTrue(MailMessage::query()->where('mail_folder_id', $sent->id)->where('subject', 'Logo check')->exists());
    }

    // ---- helpers ---------------------------------------------------------

    private function mailbox(string $name): MailAccount
    {
        $email = $name.'-'.strtolower(Str::random(8)).'@test.local';
        $box = MailAccount::query()->create(['company_id' => $this->delta->id, 'mail_host_id' => $this->host->id, 'email' => $email, 'login' => $email, 'password' => 'any',
            'display_name' => 'Merchandising']);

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

        return $this->withToken(app(IssueApiToken::class)->forUser($user ?? $this->rafiq, $this->delta->id, 'Test token')['plain']);
    }
}
