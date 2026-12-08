<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Mail\Imap\ImapConnection;
use App\Modules\Mail\Jobs\SyncMailbox;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailAttachment;
use App\Modules\Mail\Models\MailboxFolder;
use App\Modules\Mail\Models\MailHost;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Mail\Support\MailServer;
use App\Modules\Platform\Support\LicensedModules;
use App\Modules\Tenancy\Models\Company;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\TenantFixture;
use Tests\TestCase;

/**
 * Mail step 2 (AnnotechERP 40, plan 40/01 §3.1, §3.4): sync against the
 * GreenMail container — list data from ENVELOPE and BODYSTRUCTURE, the text
 * and HTML bodies decoded (Bangla names, quoted-printable), small attachments
 * to disk byte for byte, threads by References; flags and removals follow the
 * server; the first run takes the newest and the backfill the rest; a failing
 * mailbox backs off and says why; only due mailboxes on an approved
 * certificate are queued; the monitor is the admin's; old attachments leave
 * the disk. Skips when GreenMail is not up.
 */
class MailSyncTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n% AnnotechERP test attachment\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

    private Company $delta;

    private User $admin;

    private string $fingerprint;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fingerprint = $this->greenMail();
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);
        LicensedModules::forget();
        $this->delta = TenantFixture::company('Delta Apparels Ltd', 'DAL');
        TenantFixture::factory($this->delta, 'Norban Comtex Ltd', 'NCL');
        TenantFixture::actingAsTenant($this->delta);
        $this->admin = TenantFixture::user($this->delta, 'FACTORY_ADMIN', 'admin@delta.test');
        DB::table('company_modules')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->delta->id, 'module_code' => 'MAIL', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        LicensedModules::forget();
    }

    public function test_the_first_sync_brings_folders_mails_bodies_and_small_attachments(): void
    {
        $box = $this->mailbox();
        $this->deliver($box->email, $this->multipart($box->email));
        $this->deliver($box->email, "From: Nadia <nadia@ca.test>\r\nTo: {$box->email}\r\nSubject: RE: PO 4512\r\nMessage-ID: <def456@ca.test>\r\n"
            ."In-Reply-To: <abc123@ca.test>\r\nReferences: <yyy@ca.test> <abc123@ca.test>\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n> earlier\r\nConfirmed, thanks.\r\n");

        $this->as($this->admin)->postJson("/api/v1/mail/mailboxes/{$box->id}/sync")->assertOk()->assertJsonPath('data.queued', true);

        $box->refresh();
        $this->assertSame(['IDLE', 'OK', 2, 0], [$box->sync_state, $box->status, $box->last_sync_new, $box->fail_count]);
        $inbox = MailboxFolder::query()->where('mail_account_id', $box->id)->where('kind', 'inbox')->firstOrFail();
        $this->assertSame([2, 2, 2], [$inbox->local_messages, $inbox->local_unread, $inbox->server_messages]);

        $po = MailMessage::query()->where('message_id', '<abc123@ca.test>')->firstOrFail();
        $this->assertSame('PO 4512 — revised', $po->subject);
        $this->assertSame(['রফিক Hasan', 'rafiq@ca.test'], [$po->from_name, $po->from_email]);
        $this->assertSame([['name' => null, 'email' => $box->email], ['name' => 'Other', 'email' => 'o@x.test']], $po->to);
        $this->assertStringContainsString('qty — 21,600', $po->text_body);
        $this->assertSame('Dear team, qty — 21,600', $po->preview);
        $this->assertStringContainsString('<b>qty</b>', gzdecode(Storage::disk('local')->get($po->html_file)));
        $this->assertTrue($po->has_attachments);
        $this->assertFalse($po->is_read);

        $pdf = MailAttachment::query()->where('mail_message_id', $po->id)->firstOrFail();
        $this->assertSame(['PO 4512.pdf', 'application/pdf', 'STORED'], [$pdf->filename, $pdf->mime, $pdf->state]);
        $this->assertSame(self::PDF, Storage::disk('local')->get($pdf->stored_path)); // decoded byte for byte

        // A reply joins its thread by References; quoted lines stay out of the preview.
        $reply = MailMessage::query()->where('message_id', '<def456@ca.test>')->firstOrFail();
        $this->assertSame($po->thread_key, $reply->thread_key);
        $this->assertSame('Confirmed, thanks.', $reply->preview);
    }

    public function test_flags_and_removals_follow_the_server(): void
    {
        $box = $this->mailbox();
        $this->deliver($box->email, "From: a@x.test\r\nTo: {$box->email}\r\nSubject: One\r\n\r\nfirst\r\n");
        $this->deliver($box->email, "From: b@x.test\r\nTo: {$box->email}\r\nSubject: Two\r\n\r\nsecond\r\n");
        $this->sync($box);
        $two = MailMessage::query()->where('subject', 'Two')->firstOrFail();

        // Outlook reads "One" and deletes "Two".
        $imap = $this->imap($box->email);
        $imap->command('SELECT "INBOX"');
        $imap->command('UID STORE 1 +FLAGS (\\Seen \\Flagged)');
        $imap->command('UID STORE 2 +FLAGS (\\Deleted)');
        $imap->command('EXPUNGE');
        $imap->close();

        MailboxFolder::query()->where('mail_account_id', $box->id)->update(['flags_checked_at' => now()->subHour()]);
        $this->sync($box);

        $one = MailMessage::query()->where('subject', 'One')->firstOrFail();
        $this->assertTrue($one->is_read);
        $this->assertTrue($one->is_flagged);
        $this->assertNull(MailMessage::query()->find($two->id));
        $inbox = MailboxFolder::query()->where('mail_account_id', $box->id)->where('kind', 'inbox')->firstOrFail();
        $this->assertSame([1, 0], [$inbox->local_messages, $inbox->local_unread]);
    }

    public function test_the_first_run_takes_the_newest_and_the_backfill_brings_the_rest(): void
    {
        config(['webmail.first_batch' => 2, 'webmail.backfill_batch' => 2, 'webmail.backfill' => 'night']);
        $this->travelTo(now('Asia/Dhaka')->setTime(11, 0)); // daytime: no backfill on its own
        $box = $this->mailbox();
        foreach (range(1, 5) as $n) {
            $this->deliver($box->email, "From: a@x.test\r\nTo: {$box->email}\r\nSubject: Mail {$n}\r\n\r\nbody {$n}\r\n");
        }

        $this->sync($box);
        $inbox = MailboxFolder::query()->where('mail_account_id', $box->id)->where('kind', 'inbox')->firstOrFail();
        $this->assertSame(['Mail 4', 'Mail 5'], MailMessage::query()->orderBy('uid')->pluck('subject')->all());
        $this->assertSame([4, 5, 5, false], [$inbox->backfill_uid, $inbox->last_uid, $inbox->window_messages, $inbox->backfill_done]);

        // "Bring older mail now" does not wait for the night.
        $this->as($this->admin)->postJson("/api/v1/mail/mailboxes/{$box->id}/sync", ['backfill' => true])->assertOk();
        $inbox->refresh();
        $this->assertSame(5, MailMessage::query()->count());
        $this->assertTrue($inbox->backfill_done);

        // New mail afterwards: only what is above the last UID.
        $this->deliver($box->email, "From: a@x.test\r\nTo: {$box->email}\r\nSubject: Mail 6\r\n\r\nbody 6\r\n");
        $this->sync($box);
        $this->assertSame(6, MailMessage::query()->count());
        $this->assertSame(1, $box->fresh()->last_sync_new);
    }

    public function test_a_failing_mailbox_backs_off_and_says_why(): void
    {
        $box = $this->mailbox();
        $box->host->forceFill(['imap_fingerprint' => str_repeat('0', 64)])->save(); // another certificate than the server's

        // The scheduled runs (a hand "Sync now" starts the count afresh, so the job itself here).
        $this->runJob($box);
        $box->refresh();
        $this->assertSame(['ERROR', 'CERTIFICATE', 1], [$box->sync_state, $box->status, $box->fail_count]);
        $this->assertEqualsWithDelta(now()->addMinute()->timestamp, $box->next_sync_at->timestamp, 5);

        $this->runJob($box);
        $box->refresh();
        $this->assertSame(2, $box->fail_count);
        $this->assertEqualsWithDelta(now()->addMinutes(2)->timestamp, $box->next_sync_at->timestamp, 5);

        // Approved again: back to normal, the failures forgotten.
        $box->host->forceFill(['imap_fingerprint' => $this->fingerprint])->save();
        $this->sync($box);
        $this->assertSame(['IDLE', 'OK', 0], [$box->fresh()->sync_state, $box->fresh()->status, $box->fresh()->fail_count]);
    }

    public function test_only_due_mailboxes_on_an_approved_certificate_are_queued(): void
    {
        $due = $this->mailbox();
        $later = $this->mailbox();
        $later->forceFill(['next_sync_at' => now()->addMinutes(5)])->save();
        $unapproved = $this->mailbox(approved: false);

        $this->artisan('mail:dispatch')->assertSuccessful();

        $this->assertNotNull($due->fresh()->last_sync_ok_at); // queued, and run (the test queue is synchronous)
        $this->assertNull($later->fresh()->last_sync_at);
        $this->assertNull($unapproved->fresh()->last_sync_at);

        // A company without Mail is left alone.
        DB::table('company_modules')->where('company_id', $this->delta->id)->update(['enabled' => false]);
        LicensedModules::forget();
        $due->forceFill(['next_sync_at' => null, 'last_sync_at' => null])->save();
        $this->artisan('mail:dispatch')->assertSuccessful();
        $this->assertNull($due->fresh()->last_sync_at);
    }

    public function test_the_monitor_shows_each_mailbox_and_is_for_admins(): void
    {
        $box = $this->mailbox();
        $this->deliver($box->email, "From: a@x.test\r\nTo: {$box->email}\r\nSubject: Hello\r\n\r\nhi\r\n");
        $this->sync($box);

        $res = $this->as($this->admin)->getJson('/api/v1/mail/monitor')->assertOk();
        $row = collect($res->json('data.rows'))->firstWhere('email', $box->email);
        $this->assertSame(['IDLE', 1, 1, 100, true], [$row['sync_state'], $row['local_messages'], $row['unread'], $row['progress'], $row['backfill_done']]);
        $this->assertSame(1, $res->json('data.totals.mailboxes'));

        $merch = TenantFixture::user($this->delta, 'MERCHANDISER', 'merch@delta.test');
        TenantFixture::actingAsTenant($this->delta);
        $this->as($merch)->getJson('/api/v1/mail/monitor')->assertForbidden();
        $this->as($merch)->postJson("/api/v1/mail/mailboxes/{$box->id}/sync")->assertForbidden();
    }

    public function test_attachments_past_their_days_leave_the_disk_and_big_ones_never_come(): void
    {
        $box = $this->mailbox();
        $this->deliver($box->email, $this->multipart($box->email));
        $this->sync($box);
        $box->forceFill(['auto_download_mb' => 0])->save(); // the next mail's attachment stays on the server
        $this->deliver($box->email, str_replace(['<abc123@ca.test>', 'PO 4512 — revised'], ['<other@ca.test>', 'Again'], $this->multipart($box->email)));
        $this->sync($box);

        // The first came down in the same run; the second waits on the server until someone opens it.
        $states = MailAttachment::query()->join('mail_messages as m', 'm.id', '=', 'mail_attachments.mail_message_id')
            ->orderBy('m.uid')->pluck('mail_attachments.state')->all();
        $this->assertSame(['STORED', 'REMOTE'], $states);

        $stored = MailAttachment::query()->where('state', 'STORED')->firstOrFail();
        $path = $stored->stored_path;
        $stored->forceFill(['stored_at' => now()->subDays(91)])->save();
        $this->artisan('mail:prune-attachments')->assertSuccessful();
        $stored->refresh();
        $this->assertSame(['REMOTE', null], [$stored->state, $stored->stored_path]);
        Storage::disk('local')->assertMissing($path);
    }

    // ---- helpers ---------------------------------------------------------

    private function mailbox(bool $approved = true): MailAccount
    {
        $host = MailHost::query()->create([
            'company_id' => $this->delta->id, 'name' => 'GreenMail '.Str::random(6), 'imap_host' => 'mailtest', 'imap_port' => 3993, 'imap_encryption' => 'ssl',
            'smtp_host' => 'mailtest', 'smtp_port' => 3465, 'smtp_encryption' => 'ssl', 'auth_mode' => 'MAILBOX',
            'imap_fingerprint' => $approved ? $this->fingerprint : null,
        ]);
        $email = 'sync-'.strtolower(Str::random(10)).'@test.local';

        return MailAccount::query()->create([
            'company_id' => $this->delta->id, 'mail_host_id' => $host->id, 'email' => $email, 'login' => $email, 'password' => 'any',
        ])->load('host');
    }

    private function sync(MailAccount $box): void
    {
        $this->as($this->admin)->postJson("/api/v1/mail/mailboxes/{$box->id}/sync")->assertOk();
    }

    private function runJob(MailAccount $box): void
    {
        app()->call([new SyncMailbox($box->id, $box->company_id), 'handle']);
        TenantFixture::actingAsTenant($this->delta);
    }

    private function multipart(string $to): string
    {
        $from = '=?UTF-8?B?'.base64_encode('রফিক Hasan').'?= <rafiq@ca.test>';
        $subject = '=?UTF-8?B?'.base64_encode('PO 4512 — revised').'?=';
        $pdf = chunk_split(base64_encode(self::PDF), 76, "\r\n");

        return "From: {$from}\r\nTo: {$to}, Other <o@x.test>\r\nSubject: {$subject}\r\nMessage-ID: <abc123@ca.test>\r\nReferences: <yyy@ca.test>\r\n"
            ."Date: Sat, 05 Dec 2026 10:42:00 +0600\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"B1\"\r\n\r\n"
            ."--B1\r\nContent-Type: multipart/alternative; boundary=\"B2\"\r\n\r\n"
            ."--B2\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nDear team, qty =E2=80=94 21,600\r\n"
            ."--B2\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<p>Dear team, <b>qty</b> 21,600</p>\r\n--B2--\r\n"
            ."--B1\r\nContent-Type: application/pdf; name=\"PO 4512.pdf\"\r\nContent-Disposition: attachment; filename=\"PO 4512.pdf\"\r\n"
            ."Content-Transfer-Encoding: base64\r\n\r\n{$pdf}--B1--\r\n";
    }

    /** One message into GreenMail over plain SMTP. */
    private function deliver(string $to, string $message): void
    {
        $smtp = @fsockopen('mailtest', 3025, $no, $text, 5);
        $this->assertNotFalse($smtp, 'GreenMail SMTP is not reachable.');
        stream_set_timeout($smtp, 5);
        $expect = function (string $code) use ($smtp): void {
            for ($i = 0; $i < 20 && ($line = fgets($smtp)) !== false; $i++) {
                if (preg_match('/^\d{3} /', $line)) {
                    $this->assertStringStartsWith($code, $line);

                    return;
                }
            }
            $this->fail("GreenMail SMTP did not answer {$code}.");
        };
        $expect('220');
        foreach (['HELO test.local' => '250', 'MAIL FROM:<sender@x.test>' => '250', "RCPT TO:<{$to}>" => '250', 'DATA' => '354'] as $line => $code) {
            fwrite($smtp, $line."\r\n");
            $expect($code);
        }
        fwrite($smtp, $message."\r\n.\r\n");
        $expect('250');
        fwrite($smtp, "QUIT\r\n");
        fclose($smtp);
    }

    /** Acting as Outlook would, straight on the server. */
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

    private function as(User $user): static
    {
        $this->flushHeaders();

        return $this->withToken(app(IssueApiToken::class)->forUser($user, $this->delta->id, 'Test token')['plain']);
    }
}
