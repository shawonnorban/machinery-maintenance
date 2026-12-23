<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Modules\Mail\Adapters\ImapAdapter;
use App\Modules\Mail\Imap\Mime;
use App\Modules\Mail\Support\MailAdapters;
use App\Modules\Mail\Support\MailConnectionFailed;
use App\Modules\Mail\Support\MailFolder;
use App\Modules\Mail\Support\MailFolderStatus;
use App\Modules\Mail\Support\MailServer;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Mail step 0 (AnnotechERP 40): the adapter's ground rules — never an
 * unencrypted connection, a pinned certificate or a properly signed one, the
 * part each folder plays — and, against the GreenMail container
 * (`docker compose --profile mail up -d mailtest`), that webklex really logs
 * in, lists and counts, and that a wrong or missing pin is refused as a
 * certificate failure. The GreenMail tests skip when the container is not up.
 */
class MailAdapterTest extends TestCase
{
    private const HOST = 'mailtest';

    private const IMAPS = 3993;

    private const SMTP = 3025;

    public function test_a_server_setting_is_checked_and_a_pin_is_a_sha256_fingerprint(): void
    {
        $ok = new MailServer('imap', 'mail.norbangroup.com', 993, 'ssl', 'shawon.mis', 'secret', str_repeat('ab', 32));
        $this->assertSame('***', $ok->__debugInfo()['password']);
        $this->assertStringNotContainsString('secret', print_r($ok, true));

        // As Norban's Outlook has it (user, 2026-12-23): POP3 on 110 with security None.
        $this->assertSame(['pop3', 'none'], [($p = new MailServer('pop3', 'mail.norbangroup.com', 110, 'none', 'shawon.mis', 'p'))->protocol, $p->encryption]);

        foreach ([
            fn () => new MailServer('imap', 'mail.norbangroup.com', 143, 'tls13', 'u', 'p'),
            fn () => new MailServer('nntp', 'mail.norbangroup.com', 119, 'ssl', 'u', 'p'),
            fn () => new MailServer('imap', '', 993, 'ssl', 'u', 'p'),
            fn () => new MailServer('imap', 'mail.norbangroup.com', 993, 'ssl', 'u', 'p', 'AB:CD'),
        ] as $make) {
            try {
                $make();
                $this->fail('An unsafe or broken server setting was accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_each_folder_knows_its_part_from_the_flag_or_the_usual_name(): void
    {
        $this->assertSame('inbox', MailFolder::make('INBOX', 'INBOX', '.', [])->kind);
        $this->assertSame('sent', MailFolder::make('INBOX.Sent', 'Sent', '.', ['\\Sent'])->kind);
        $this->assertSame('sent', MailFolder::make('Sent Items', 'Sent Items', '/', [])->kind);
        $this->assertSame('trash', MailFolder::make('Deleted Items', 'Deleted Items', '/', [])->kind);
        $this->assertSame('junk', MailFolder::make('Junk E-mail', 'Junk E-mail', '/', [])->kind);
        $this->assertSame('drafts', MailFolder::make('INBOX.Drafts', 'Drafts', '.', ['\\HasNoChildren'])->kind);
        $this->assertSame('other', MailFolder::make('INBOX.C&A', 'C&A', '.', [])->kind);
        $this->assertFalse(MailFolder::make('Archive', 'Archive', '/', ['\\Noselect'])->selectable);

        $status = MailFolderStatus::fromServer(['MESSAGES' => '12', 'UNSEEN' => 3, 'uidnext' => 40, 'uidvalidity' => 1796490539]);
        $this->assertSame([12, 3, 40, 1796490539, null], [$status->messages, $status->unseen, $status->uidNext, $status->uidValidity, $status->highestModSeq]);
    }

    public function test_bangla_text_survives_the_preview_and_the_html_reading(): void
    {
        // "অ" is E0 A6 85; a line split without /u took 0x85 for a line end and broke the text (2026-12-06).
        $text = "প্রিয় সবাই,\r\n\r\nআগামী সোমবার অগ্নি মহড়া হবে।\r\n> আগের মেইল";
        $this->assertSame('প্রিয় সবাই, আগামী সোমবার অগ্নি মহড়া হবে।', Mime::preview($text));
        $this->assertSame("প্রিয় সবাই,\nআগামী অগ্নি মহড়া", Mime::textOf('<p>প্রিয় সবাই,</p><p>আগামী <b>অগ্নি মহড়া</b></p>'));
        $this->assertSame('প্রশাসন বিভাগ', Mime::words('=?UTF-8?B?'.base64_encode('প্রশাসন বিভাগ').'?='));
    }

    public function test_imap_is_the_only_adapter_so_far(): void
    {
        $this->assertInstanceOf(ImapAdapter::class, app(MailAdapters::class)->for('imap'));
        $this->expectException(InvalidArgumentException::class);
        app(MailAdapters::class)->for('graph');
    }

    public function test_it_logs_in_lists_and_counts_on_a_pinned_certificate(): void
    {
        $pin = $this->greenMailFingerprint();
        $user = 'step0-'.bin2hex(random_bytes(4)).'@test.local';
        $this->deliver($user, 'PO 4512 revised quantity');

        $imap = new ImapAdapter;
        $imap->connect(new MailServer('imap', self::HOST, self::IMAPS, 'ssl', $user, 'any', $pin, 10));
        try {
            $this->assertContains('IMAP4REV1', $imap->capabilities());
            $this->assertContains('IDLE', $imap->capabilities());

            $inbox = collect($imap->folders())->firstWhere('kind', 'inbox');
            $this->assertNotNull($inbox);
            $this->assertTrue($inbox->selectable);

            $status = $imap->status($inbox->path);
            $this->assertSame(1, $status->messages);
            $this->assertSame(1, $status->unseen);
            $this->assertNotNull($status->uidValidity);
            $this->assertSame(2, $status->uidNext);
        } finally {
            $imap->disconnect();
        }
    }

    public function test_a_wrong_or_missing_pin_is_refused_as_a_certificate_failure(): void
    {
        $this->greenMailFingerprint();

        foreach ([str_repeat('0', 64), null] as $pin) {
            try {
                (new ImapAdapter)->connect(new MailServer('imap', self::HOST, self::IMAPS, 'ssl', 'nobody@test.local', 'x', $pin, 10));
                $this->fail('A certificate that is neither trusted nor pinned was accepted.');
            } catch (MailConnectionFailed $e) {
                $this->assertSame(MailConnectionFailed::CERTIFICATE, $e->reason);
            }
        }
    }

    public function test_a_server_that_cannot_be_reached_says_so(): void
    {
        try {
            (new ImapAdapter)->connect(new MailServer('imap', '127.0.0.1', 1, 'ssl', 'u', 'p', null, 3));
            $this->fail('Connected to a closed port.');
        } catch (MailConnectionFailed $e) {
            $this->assertSame(MailConnectionFailed::UNREACHABLE, $e->reason);
        }
    }

    /** GreenMail's self-signed certificate, read the way step 1's "Test connection" will show it to the admin. */
    private function greenMailFingerprint(): string
    {
        $context = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false]]);
        $socket = @stream_socket_client('ssl://'.self::HOST.':'.self::IMAPS, $no, $text, 3, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            $this->markTestSkipped('GreenMail is not running: docker compose --profile mail up -d mailtest');
        }
        $fingerprint = openssl_x509_fingerprint(stream_context_get_params($socket)['options']['ssl']['peer_certificate'], 'sha256');
        fclose($socket);

        return (string) $fingerprint;
    }

    /** One plain message into GreenMail over SMTP (no auth: GreenMail takes any sender). */
    private function deliver(string $to, string $subject): void
    {
        $smtp = @fsockopen(self::HOST, self::SMTP, $no, $text, 5);
        $this->assertNotFalse($smtp, 'GreenMail SMTP is not reachable.');
        stream_set_timeout($smtp, 5);
        // Read up to the reply line that ends the server's answer ("250 …", not "250-…").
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
        foreach (['HELO test.local' => '250', 'MAIL FROM:<buyer@example.test>' => '250', "RCPT TO:<{$to}>" => '250', 'DATA' => '354'] as $line => $code) {
            fwrite($smtp, $line."\r\n");
            $expect($code);
        }
        fwrite($smtp, "From: buyer@example.test\r\nTo: {$to}\r\nSubject: {$subject}\r\n\r\nPlease confirm.\r\n.\r\n");
        $expect('250');
        fwrite($smtp, "QUIT\r\n");
        fclose($smtp);
    }
}
