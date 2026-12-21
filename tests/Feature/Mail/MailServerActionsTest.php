<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Mail\Events\MailEvent;
use App\Modules\Mail\Imap\ImapConnection;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailboxFolder;
use App\Modules\Mail\Models\MailHost;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Mail\Models\MailPendingAction;
use App\Modules\Mail\Support\MailServer;
use App\Modules\Mail\Sync\MessageStore;
use App\Modules\Platform\Support\LicensedModules;
use App\Modules\Tenancy\Models\Company;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\TenantFixture;
use Tests\TestCase;

/**
 * Mail step 3 (AnnotechERP 40) against GreenMail: what a person does on the
 * mail screen reaches the server — opening reads it (\Seen), Follow Up flags
 * it, Delete moves it to the server's Trash — and the next sync agrees with
 * it rather than undoing it; new mail sends one event per person per sync,
 * with the count and the newest mail. Skips when GreenMail is not up.
 */
class MailServerActionsTest extends TestCase
{
    use RefreshDatabase;

    private Company $delta;

    private User $rafiq;

    private string $fingerprint;

    private MailAccount $box;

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
        DB::table('company_modules')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->delta->id, 'module_code' => 'MAIL', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        LicensedModules::forget();
        $this->rafiq = TenantFixture::user($this->delta, 'MERCHANDISING_HEAD', 'rafiq@delta.test');
        TenantFixture::actingAsTenant($this->delta);

        $host = MailHost::query()->create(['company_id' => $this->delta->id, 'name' => 'GreenMail', 'imap_host' => 'mailtest', 'imap_port' => 3993, 'imap_encryption' => 'ssl',
            'smtp_host' => 'mailtest', 'smtp_port' => 3465, 'smtp_encryption' => 'ssl', 'auth_mode' => 'MAILBOX', 'imap_fingerprint' => $this->fingerprint]);
        $email = 'act-'.strtolower(Str::random(10)).'@test.local';
        $this->box = MailAccount::query()->create(['company_id' => $this->delta->id, 'mail_host_id' => $host->id, 'email' => $email, 'login' => $email, 'password' => 'any']);
        $this->box->forceFill(['user_id' => $this->rafiq->id])->save();

        $imap = $this->imap();
        $imap->command('CREATE "Trash"'); // GreenMail starts with an Inbox only
        $imap->close();
    }

    public function test_reading_flagging_and_deleting_here_reach_the_server_and_sync_keeps_them(): void
    {
        $this->deliver('Alpha');
        $this->deliver('Beta');
        $this->as()->postJson('/api/v1/mail/refresh')->assertOk()->assertJsonPath('data.queued', 1);
        $alpha = MailMessage::query()->where('subject', 'Alpha')->firstOrFail();
        $beta = MailMessage::query()->where('subject', 'Beta')->firstOrFail();

        // Opening reads it; Follow Up flags it; Delete takes it to Trash.
        $this->as()->getJson("/api/v1/mail/messages/{$alpha->id}")->assertOk();
        $this->as()->postJson('/api/v1/mail/messages/flags', ['ids' => [$alpha->id], 'flagged' => true])->assertOk();
        $this->as()->postJson('/api/v1/mail/messages/move', ['ids' => [$beta->id], 'to' => 'trash'])->assertOk();
        $this->assertSame(0, MailPendingAction::query()->count()); // all reached the server

        $imap = $this->imap();
        $imap->command('EXAMINE "INBOX"');
        $inbox = $this->flagsOf($imap);
        $this->assertSame([1], array_keys($inbox));
        $this->assertContains('\\seen', $inbox[1]);
        $this->assertContains('\\flagged', $inbox[1]);
        $imap->command('EXAMINE "Trash"');
        $this->assertCount(1, $this->flagsOf($imap));
        $imap->close();
        $this->assertNull(MailMessage::query()->find($beta->id));
        // Deleted Items shows it at once: a sync runs right after the move, not at the next minute's (user, 2026-12-21).
        $trash = MailboxFolder::query()->where('mail_account_id', $this->box->id)->where('kind', 'trash')->firstOrFail();
        $this->assertSame(['Beta'], MailMessage::query()->where('mail_folder_id', $trash->id)->whereNull('hidden_at')->pluck('subject')->all());

        // The next sync agrees: Alpha read and flagged in the Inbox, Beta in Trash.
        MailboxFolder::query()->where('mail_account_id', $this->box->id)->update(['flags_checked_at' => now()->subHour()]);
        $this->as()->postJson('/api/v1/mail/refresh')->assertOk();
        $alpha->refresh();
        $this->assertTrue($alpha->is_read && $alpha->is_flagged);
        $this->assertSame(['Beta'], MailMessage::query()->where('mail_folder_id', $trash->id)->pluck('subject')->all());
        $workspace = $this->as()->getJson('/api/v1/mail/workspace')->assertOk();
        $this->assertSame(0, $workspace->json('data.inbox.unread'));
    }

    public function test_new_mail_tells_each_person_once_per_sync(): void
    {
        // The first sync brings the history in — that is not "new mail", so no toast for it.
        $this->deliver('Old');
        Event::fake([MailEvent::class]);
        $this->as()->postJson('/api/v1/mail/refresh')->assertOk();
        Event::assertDispatched(MailEvent::class, fn (MailEvent $e): bool => $e->kind === 'changed');
        Event::fake([MailEvent::class]);

        $this->deliver('One');
        $this->deliver('Two');
        $this->as()->postJson('/api/v1/mail/refresh')->assertOk();

        Event::assertDispatchedTimes(MailEvent::class, 1);
        Event::assertDispatched(MailEvent::class, fn (MailEvent $e): bool => $e->userId === $this->rafiq->id && $e->kind === 'new'
            && $e->data['count'] === 2 && $e->data['subject'] === 'Two' && $e->data['email'] === $this->box->email);
    }

    // ---- helpers ---------------------------------------------------------

    /** @return array<int, list<string>> uid => lower-case flags */
    private function flagsOf(ImapConnection $imap): array
    {
        $out = [];
        foreach ($imap->command('UID FETCH 1:* (UID FLAGS)') as $values) {
            $data = MessageStore::fetchData($values);
            if ($data !== null && isset($data['UID'])) {
                $out[(int) $data['UID']] = array_map('strtolower', (array) $data['FLAGS']);
            }
        }

        return $out;
    }

    private function deliver(string $subject): void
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
        foreach (['HELO test.local', 'MAIL FROM:<buyer@x.test>', "RCPT TO:<{$this->box->email}>", 'DATA'] as $line) {
            fwrite($smtp, $line."\r\n");
            $expect();
        }
        fwrite($smtp, "From: Buyer <buyer@x.test>\r\nTo: {$this->box->email}\r\nSubject: {$subject}\r\n\r\n{$subject} body\r\n.\r\n");
        $expect();
        fwrite($smtp, "QUIT\r\n");
        fclose($smtp);
        usleep(200000);
    }

    private function imap(): ImapConnection
    {
        $imap = new ImapConnection;
        $imap->open(new MailServer('imap', 'mailtest', 3993, 'ssl', $this->box->email, 'any', $this->fingerprint, 10));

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

    private function as(): static
    {
        $this->flushHeaders();

        return $this->withToken(app(IssueApiToken::class)->forUser($this->rafiq, $this->delta->id, 'Test token')['plain']);
    }
}
