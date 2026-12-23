<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Mail\Imap\BodyParts;
use App\Modules\Mail\Imap\Mime;
use App\Modules\Mail\Jobs\SyncMailbox;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailAttachment;
use App\Modules\Mail\Models\MailboxFolder;
use App\Modules\Mail\Models\MailHost;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Mail\Pop3\Pop3Mailbox;
use App\Modules\Mail\Pop3\RawMessage;
use App\Modules\Mail\Support\MailServer;
use App\Modules\Mail\Sync\Pop3Sync;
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
 * Mail over POP3, set the way Norban's Outlook is (user, 2026-12-23:
 * "Incoming এ POP3 port 110 … Outgoing এ SMTP port 25 ও SSL/TLS এ None"),
 * against GreenMail's POP3 (3110, no security): the Inbox comes in with its
 * files, Sent / Deleted Items / Junk / Archive are the ERP's own, a move or
 * delete stays here and the mail never comes back, the server's copy is
 * never removed, under LIST a mail opens from the POP3 server, a sent mail's
 * copy goes into Sent Items here; the form takes POP3, None and the user
 * name as Outlook has it. Skips when GreenMail is not up.
 */
class MailPop3Test extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n% AnnotechERP POP3 test\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

    private Company $delta;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $socket = @stream_socket_client('tcp://mailtest:3110', $no, $text, 3);
        if ($socket === false) {
            $this->markTestSkipped('GreenMail is not running: docker compose --profile mail up -d mailtest');
        }
        fclose($socket);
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

    public function test_the_inbox_comes_in_over_pop3_with_its_files_and_the_other_folders_are_the_erps_own(): void
    {
        $box = $this->mailbox();
        $this->deliver($box->email, $this->multipart($box->email));
        $this->runJob($box);
        $box->refresh();
        $this->assertSame(['IDLE', 'OK', 1], [$box->sync_state, $box->status, $box->last_sync_new]);

        $folders = MailboxFolder::query()->where('mail_account_id', $box->id)->pluck('kind', 'path')->all();
        $this->assertEqualsCanonicalizing(['INBOX' => 'inbox', 'Sent' => 'sent', 'Trash' => 'trash', 'Junk' => 'junk', 'Archive' => 'archive'], $folders);

        $m = MailMessage::query()->where('mail_account_id', $box->id)->with('attachments', 'folder')->firstOrFail();
        $this->assertSame('inbox', $m->folder->kind);
        $this->assertSame(['PO 4512 — revised', 'রফিক Hasan', 'rafiq@ca.test'], [$m->subject, $m->from_name, $m->from_email]);
        $this->assertSame([$box->email, 'o@x.test'], array_column($m->to, 'email'));
        $this->assertSame('<abc123@ca.test>', $m->message_id);
        $this->assertSame('Dear team, qty — 21,600', $m->preview);
        $this->assertStringContainsString('<b>qty</b>', (string) gzdecode((string) Storage::disk('local')->get($m->html_file)));
        $pdf = $m->attachments->firstOrFail();
        $this->assertSame(['PO 4512.pdf', 'application/pdf', '2', 'STORED'], [$pdf->filename, $pdf->mime, $pdf->section, $pdf->state]);
        $this->assertSame(self::PDF, Storage::disk('local')->get($pdf->stored_path));
        $this->assertSame('IN', DB::table('mail_pop_uidls')->where('mail_account_id', $box->id)->value('state'));

        // Again: nothing new, nothing twice.
        $this->runJob($box);
        $this->assertSame(1, MailMessage::query()->where('mail_account_id', $box->id)->count());
    }

    public function test_a_move_or_delete_stays_here_never_comes_back_and_the_server_keeps_its_copy(): void
    {
        $box = $this->mailbox();
        $box->forceFill(['user_id' => $this->admin->id])->save();
        $this->deliver($box->email, $this->multipart($box->email));
        $this->deliver($box->email, "From: Nadia <nadia@ca.test>\r\nTo: {$box->email}\r\nSubject: Lab dip\r\nMessage-ID: <lab1@ca.test>\r\n\r\nApproved.\r\n");
        $this->runJob($box);
        $po = MailMessage::query()->where('message_id', '<abc123@ca.test>')->firstOrFail();
        $lab = MailMessage::query()->where('message_id', '<lab1@ca.test>')->firstOrFail();
        $trash = MailboxFolder::query()->where('mail_account_id', $box->id)->where('kind', 'trash')->firstOrFail();

        // Read here: stays here.
        $this->as($this->admin)->postJson('/api/v1/mail/messages/flags', ['ids' => [$lab->id], 'read' => true])->assertOk();
        $this->assertTrue($lab->fresh()->is_read);
        $this->assertSame(0, DB::table('mail_pending_actions')->count());

        // Deleted: into Deleted Items here at once (the push job runs on the sync queue here).
        $this->as($this->admin)->postJson('/api/v1/mail/messages/move', ['ids' => [$po->id], 'to' => 'trash'])->assertOk();
        $po->refresh();
        $this->assertSame([$trash->id, null], [$po->mail_folder_id, $po->hidden_at]);
        $this->assertSame(1, $trash->fresh()->total_count ?? MailMessage::query()->where('mail_folder_id', $trash->id)->count());

        // Deleted for good from Deleted Items: gone here, its files too.
        $file = MailAttachment::query()->where('mail_message_id', $po->id)->value('stored_path');
        $this->as($this->admin)->postJson('/api/v1/mail/messages/move', ['ids' => [$po->id], 'to' => 'trash'])->assertOk();
        $this->assertNull(MailMessage::query()->find($po->id));
        Storage::disk('local')->assertMissing($file);

        // The next run does not bring it back, and the server still has both (Outlook's "Leave a copy").
        $this->runJob($box);
        $this->assertSame(['<lab1@ca.test>'], MailMessage::query()->where('mail_account_id', $box->id)->pluck('message_id')->all());
        $this->assertSame(2, $this->pop($box->email)->stat()[0]);
        $this->assertTrue($lab->fresh()->is_read);
    }

    public function test_under_list_a_mail_opens_from_the_pop3_server_and_nothing_is_kept(): void
    {
        $box = $this->mailbox('LIST');
        $box->forceFill(['user_id' => $this->admin->id])->save();
        $this->deliver($box->email, $this->multipart($box->email));
        $this->runJob($box);

        $po = MailMessage::query()->where('mail_account_id', $box->id)->firstOrFail();
        $this->assertSame(['Dear team, qty — 21,600', null, null], [$po->preview, $po->getRawOriginal('text_body'), $po->html_file]);
        $pdf = MailAttachment::query()->where('mail_message_id', $po->id)->firstOrFail();
        $this->assertSame('REMOTE', $pdf->state);

        // Moved to Archive here, it still opens: the same mail on the server.
        $this->as($this->admin)->postJson('/api/v1/mail/messages/move', ['ids' => [$po->id], 'to' => 'archive'])->assertOk();
        $this->assertSame('archive', $po->fresh()->folder->kind);

        $shown = $this->as($this->admin)->getJson("/api/v1/mail/messages/{$po->id}")->assertOk();
        $this->assertStringContainsString('<b>qty</b>', $shown->json('data.html'));
        $this->as($this->admin)->get("/api/v1/mail/attachments/{$pdf->id}")->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
        $this->assertSame('REMOTE', $pdf->fresh()->state); // passed through, not kept
        $this->assertSame([], Storage::disk('local')->allFiles('mail/'.$this->delta->id.'/body'));
    }

    public function test_a_sent_mail_of_a_pop3_mailbox_goes_into_sent_items_here_whole(): void
    {
        $box = $this->mailbox('LIST');
        $raw = $this->multipart('buyer@ca.test');
        $this->assertTrue(app(Pop3Sync::class)->keepSent($box, $raw));

        $sent = MailMessage::query()->where('mail_account_id', $box->id)->with('folder', 'attachments')->firstOrFail();
        $this->assertSame(['sent', true], [$sent->folder->kind, $sent->is_read]);
        $this->assertSame('Dear team, qty — 21,600', MailMessage::query()->whereKey($sent->id)->value('text_body')); // kept: on no server to come from
        $this->assertSame('STORED', $sent->attachments->first()->state);
        $this->assertSame(self::PDF, Storage::disk('local')->get($sent->attachments->first()->stored_path));
        $this->assertSame('LOCAL', DB::table('mail_pop_uidls')->where('mail_account_id', $box->id)->value('state'));
    }

    public function test_the_form_takes_pop3_none_and_the_user_name_as_outlook_has_them(): void
    {
        $id = $this->as($this->admin)->postJson('/api/v1/erp/mail-servers', [
            'name' => 'Norban Mail', 'incoming_protocol' => 'pop3', 'imap_host' => 'mailtest', 'imap_port' => 3110, 'imap_encryption' => 'none',
            'smtp_host' => 'mailtest', 'smtp_port' => 3025, 'smtp_encryption' => 'none', 'auth_mode' => 'MAILBOX',
        ])->assertCreated()->assertJsonPath('data.incoming_protocol', 'pop3')->assertJsonPath('data.certificate_state', 'PLAIN')->json('data.id');

        // Test connection: both ends answer, no certificate to approve.
        $probe = $this->as($this->admin)->postJson("/api/v1/mail/servers/{$id}/probe")->assertOk();
        $this->assertTrue($probe->json('data.imap.plain'));
        $this->assertStringStartsWith('+OK', $probe->json('data.imap.greeting'));
        $this->assertNull($probe->json('data.imap.error'));
        $this->assertStringStartsWith('220', $probe->json('data.smtp.greeting'));

        // The user name is the part before @, as typed in Outlook, and follows a changed address.
        $box = $this->as($this->admin)->postJson('/api/v1/erp/mail-mailboxes', ['mail_host_id' => $id, 'user_id' => $this->admin->id, 'email' => 'Shawon.MIS@test.local', 'password' => 'any'])
            ->assertCreated()->assertJsonPath('data.login', 'shawon.mis')->json('data');
        $this->as($this->admin)->patchJson("/api/v1/erp/mail-mailboxes/{$box['id']}", ['email' => 'hasan.mis@test.local'])->assertOk()->assertJsonPath('data.login', 'hasan.mis');

        // Test login over POP3: the Inbox's count (GreenMail's user name is the whole address, a fresh one each run).
        $address = 'pop-'.strtolower(Str::random(10)).'@test.local';
        $this->as($this->admin)->patchJson("/api/v1/erp/mail-mailboxes/{$box['id']}", ['email' => $address, 'login' => $address])->assertOk();
        $this->deliver($address, "From: a@ca.test\r\nTo: {$address}\r\nSubject: One\r\n\r\nx\r\n");
        $this->as($this->admin)->postJson("/api/v1/mail/mailboxes/{$box['id']}/test")->assertOk()
            ->assertJsonPath('data.result.status', 'OK')->assertJsonPath('data.result.inbox.messages', 1)->assertJsonPath('data.result.folders.0.kind', 'inbox');

        // POP3 → IMAP starts the mailboxes again from the server.
        $this->runJob(MailAccount::query()->findOrFail($box['id']));
        $this->assertSame(1, MailMessage::query()->where('mail_account_id', $box['id'])->count());
        $this->as($this->admin)->patchJson("/api/v1/erp/mail-servers/{$id}", ['incoming_protocol' => 'imap', 'imap_port' => 3143])->assertOk();
        $this->assertSame(0, MailMessage::query()->where('mail_account_id', $box['id'])->count());
        $this->assertSame(0, MailboxFolder::query()->where('mail_account_id', $box['id'])->count());
    }

    public function test_a_whole_mail_reads_into_imaps_envelope_and_structure(): void
    {
        $name = rawurlencode('পিও ৪৫১২.pdf');
        $raw = "Received: from mx (mx [1.2.3.4]); Tue, 22 Dec 2026 09:15:00 +0600\r\nFrom: \"Hasan, Rafiq\" <Rafiq@CA.test>\r\nTo: undisclosed-recipients:;\r\n"
            ."Cc: a@x.test (Anis), \"B\" <b@x.test>\r\nSubject: =?UTF-8?B?".base64_encode('দাম ঠিক')."?=\r\nDate: Mon, 21 Dec 2026 18:00:00 +0600\r\n"
            ."Message-ID: <m1@ca.test>\r\nReferences: <r0@ca.test>\r\n <r1@ca.test>\r\nContent-Type: multipart/mixed;\r\n\tboundary=\"==X\"\r\n\r\npreamble\r\n"
            ."--==X\r\nContent-Type: text/plain; charset=\"windows-1252\"\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nPrice =96 ok\r\n"
            ."--==X\r\nContent-Type: application/pdf\r\nContent-Disposition: attachment;\r\n filename*0*=utf-8''".substr($name, 0, 20).";\r\n filename*1*=".substr($name, 20)."\r\n"
            ."Content-Transfer-Encoding: base64\r\n\r\n".base64_encode('pdf-bytes')."\r\n--==X--\r\n";
        $m = new RawMessage($raw);

        $env = $m->envelope();
        $this->assertSame('দাম ঠিক', Mime::words($env[1]));
        $this->assertSame([['name' => 'Hasan, Rafiq', 'email' => 'rafiq@ca.test']], Mime::addresses($env[2]));
        $this->assertNull($env[5]); // a group with nobody in it
        $this->assertSame([['name' => 'Anis', 'email' => 'a@x.test'], ['name' => 'B', 'email' => 'b@x.test']], Mime::addresses($env[6]));
        $this->assertSame('2026-12-22 03:15:00', $m->received()?->format('Y-m-d H:i:s'));
        $this->assertSame("References: <r0@ca.test> <r1@ca.test>\r\n\r\n", $m->headerFields(['REFERENCES']));

        $parts = BodyParts::of($m->structure());
        $this->assertSame(['1', 'quoted-printable', 'windows-1252'], [$parts['text']['section'], $parts['text']['encoding'], $parts['text']['charset']]);
        $this->assertSame('Price – ok', Mime::utf8(Mime::transfer((string) $m->section('1'), 'quoted-printable'), 'windows-1252'));
        $this->assertSame(['2', 'পিও ৪৫১২.pdf', false], [$parts['attachments'][0]['section'], $parts['attachments'][0]['filename'], $parts['attachments'][0]['is_inline']]);
        $this->assertSame('pdf-bytes', Mime::transfer((string) $m->section('2'), 'base64'));

        // A one-part mail is section 1; the FETCH answers come in IMAP's shape.
        $plain = Pop3Mailbox::offline([7 => "Subject: Hi\r\n\r\nJust text\r\n"]);
        $rows = $plain->command('UID FETCH 7 (UID RFC822.SIZE BODY.PEEK[1]<0.4> BODY.PEEK[HEADER.FIELDS (REFERENCES)])');
        $this->assertSame(['UID', '7', 'RFC822.SIZE', '26', 'BODY[1]<0>', 'Just', 'BODY[HEADER.FIELDS (REFERENCES)]', "\r\n"], $rows[0][2]);
        $this->assertSame([], $plain->command('UID FETCH 8 (UID BODY.PEEK[])'));
    }

    // ---- helpers ---------------------------------------------------------

    private function mailbox(string $keep = 'ALL'): MailAccount
    {
        $host = MailHost::query()->create([
            'company_id' => $this->delta->id, 'name' => 'GreenMail POP3 '.Str::random(6), 'incoming_protocol' => 'pop3',
            'imap_host' => 'mailtest', 'imap_port' => 3110, 'imap_encryption' => 'none',
            'smtp_host' => 'mailtest', 'smtp_port' => 3025, 'smtp_encryption' => 'none', 'auth_mode' => 'MAILBOX', 'keep_mode' => $keep,
        ]);
        $email = 'pop-'.strtolower(Str::random(10)).'@test.local';
        $person = TenantFixture::user($this->delta, 'MERCHANDISER', $email);
        TenantFixture::actingAsTenant($this->delta);

        return MailAccount::query()->create([
            'company_id' => $this->delta->id, 'user_id' => $person->id, 'mail_host_id' => $host->id, 'email' => $email, 'login' => $email, 'password' => 'any',
        ])->load('host');
    }

    private function runJob(MailAccount $box): void
    {
        app()->call([new SyncMailbox($box->id, $box->company_id), 'handle']);
        TenantFixture::actingAsTenant($this->delta);
    }

    private function pop(string $user): Pop3Mailbox
    {
        $pop = new Pop3Mailbox;
        $pop->open(new MailServer('pop3', 'mailtest', 3110, 'none', $user, 'any', null, 10));

        return $pop;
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

    private function as(User $user): static
    {
        $this->flushHeaders();

        return $this->withToken(app(IssueApiToken::class)->forUser($user, $this->delta->id, 'Test token')['plain']);
    }
}
