<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Modules\Api\Actions\IssueApiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailAccountUser;
use App\Modules\Mail\Models\MailAttachment;
use App\Modules\Mail\Models\MailboxFolder;
use App\Modules\Mail\Models\MailHost;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Mail\Models\MailPendingAction;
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
 * Mail step 3 (AnnotechERP 40): the mail screen's API. A person sees only
 * the mailboxes given to them (another's mail answers "not found", admin or
 * not); lists by folder, level or all Inboxes, searched (Bangla too),
 * filtered and paged; opening a mail reads it and shows it cleaned, with its
 * own pictures and thread; read / flag / move / delete act here at once and
 * wait to reach the server (an undone click cancels out); levels are one's
 * own; attachments come as downloads unless a picture or PDF.
 *
 * The mail server here is 127.0.0.1:1 — the push to it fails at once and the
 * actions stay pending, which is what these tests look at. The push itself is
 * MailServerActionsTest's, against GreenMail.
 */
class MailReadingTest extends TestCase
{
    use RefreshDatabase;

    private Company $delta;

    private User $rafiq;

    private User $nadia;

    private MailAccount $merch;

    private MailAccount $accounts;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);
        LicensedModules::forget();
        $this->delta = TenantFixture::company('Delta Apparels Ltd', 'DAL');
        TenantFixture::factory($this->delta, 'Norban Comtex Ltd', 'NCL');
        TenantFixture::actingAsTenant($this->delta);
        DB::table('company_modules')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->delta->id, 'module_code' => 'MAIL', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        LicensedModules::forget();
        $this->rafiq = TenantFixture::user($this->delta, 'MERCHANDISING_HEAD', 'rafiq@delta.test');
        $this->nadia = TenantFixture::user($this->delta, 'MERCHANDISER', 'nadia@delta.test');
        TenantFixture::actingAsTenant($this->delta);

        $host = MailHost::query()->create(['company_id' => $this->delta->id, 'name' => 'Nowhere', 'imap_host' => '127.0.0.1', 'imap_port' => 1, 'imap_encryption' => 'ssl',
            'smtp_host' => '127.0.0.1', 'smtp_port' => 1, 'smtp_encryption' => 'ssl', 'auth_mode' => 'MAILBOX', 'imap_fingerprint' => str_repeat('a', 64)]);
        $this->merch = $this->mailbox($host, 'merchandising@norbangroup.com', [$this->rafiq]);
        $this->accounts = $this->mailbox($host, 'accounts@norbangroup.com', [$this->rafiq, $this->nadia]);
    }

    public function test_a_person_sees_only_the_mailboxes_given_to_them(): void
    {
        $this->mail($this->merch, 'inbox', 'PO 4512 revised', ['read' => false]);
        $this->mail($this->accounts, 'inbox', 'LC advice', ['read' => false]);

        $rafiq = $this->as($this->rafiq)->getJson('/api/v1/mail/workspace')->assertOk();
        $this->assertSame(['accounts@norbangroup.com', 'merchandising@norbangroup.com'], array_column($rafiq->json('data.mailboxes'), 'email'));
        $this->assertSame(2, $rafiq->json('data.inbox_unread'));
        $this->assertSame(['inbox', 'sent', 'trash'], array_column($rafiq->json('data.mailboxes.1.folders'), 'kind'));

        $nadia = $this->as($this->nadia)->getJson('/api/v1/mail/workspace')->assertOk();
        $this->assertSame(['accounts@norbangroup.com'], array_column($nadia->json('data.mailboxes'), 'email'));
        $this->assertSame(['LC advice'], array_column($this->as($this->nadia)->getJson('/api/v1/mail/messages')->json('data.rows'), 'subject'));

        // Another's mail is "not found", by id, by folder, through a level, as an attachment.
        $po = MailMessage::query()->where('subject', 'PO 4512 revised')->firstOrFail();
        $this->as($this->nadia)->getJson("/api/v1/mail/messages/{$po->id}")->assertNotFound();
        $this->as($this->nadia)->getJson('/api/v1/mail/messages?folder='.$po->mail_folder_id)->assertNotFound();
        $this->as($this->nadia)->postJson('/api/v1/mail/messages/flags', ['ids' => [$po->id], 'read' => true])->assertOk()->assertJsonPath('data.done', 0);
        $this->as($this->nadia)->postJson('/api/v1/mail/levels', ['name' => 'Merch', 'account_ids' => [$this->merch->id]])->assertUnprocessable();

        // A mailbox switched off is gone from everyone's screen.
        $this->accounts->forceFill(['active' => false])->save();
        $this->as($this->nadia)->getJson('/api/v1/mail/workspace')->assertOk()->assertJsonCount(0, 'data.mailboxes');
    }

    public function test_lists_by_folder_level_and_all_inboxes_searched_filtered_and_paged(): void
    {
        foreach (range(1, 65) as $n) {
            $this->mail($this->merch, 'inbox', "Order {$n}", ['at' => now()->subMinutes(100 - $n), 'read' => $n % 2 === 0]);
        }
        $this->mail($this->merch, 'sent', 'Our reply', []);
        $this->mail($this->accounts, 'inbox', 'আগামী সোমবার অগ্নি মহড়া', ['text' => 'প্রিয় সবাই, অগ্নি মহড়া হবে।', 'flagged' => true, 'read' => false]);

        // All Inboxes, newest first, 60 a page.
        $page = $this->as($this->rafiq)->getJson('/api/v1/mail/messages')->assertOk();
        $this->assertCount(60, $page->json('data.rows'));
        $this->assertSame('আগামী সোমবার অগ্নি মহড়া', $page->json('data.rows.0.subject'));
        $more = $this->as($this->rafiq)->getJson('/api/v1/mail/messages?cursor='.urlencode($page->json('data.cursor')))->assertOk();
        $this->assertCount(6, $more->json('data.rows'));
        $this->assertNull($more->json('data.cursor'));
        $this->assertSame('Order 1', $more->json('data.rows.5.subject'));

        // One folder; a level of the person's own.
        $sent = MailboxFolder::query()->where('mail_account_id', $this->merch->id)->where('kind', 'sent')->value('id');
        $this->assertSame(['Our reply'], array_column($this->as($this->rafiq)->getJson("/api/v1/mail/messages?folder={$sent}")->json('data.rows'), 'subject'));
        $level = $this->as($this->rafiq)->postJson('/api/v1/mail/levels', ['name' => 'Accounts', 'color' => 'green', 'account_ids' => [$this->accounts->id]])->assertCreated()->json('data.id');
        $this->assertSame(['আগামী সোমবার অগ্নি মহড়া'], array_column($this->as($this->rafiq)->getJson("/api/v1/mail/messages?level={$level}")->json('data.rows'), 'subject'));
        $this->assertSame(1, collect($this->as($this->rafiq)->getJson('/api/v1/mail/workspace')->json('data.levels'))->firstWhere('id', $level)['unread']);

        // Search (Bangla too, by a word's start) and filters.
        $this->assertSame(['আগামী সোমবার অগ্নি মহড়া'], array_column($this->as($this->rafiq)->getJson('/api/v1/mail/messages?q='.urlencode('মহড়'))->json('data.rows'), 'subject'));
        $this->assertSame(['Order 42'], array_column($this->as($this->rafiq)->getJson('/api/v1/mail/messages?q=order+42')->json('data.rows'), 'subject'));
        $this->assertCount(1, $this->as($this->rafiq)->getJson('/api/v1/mail/messages?filter=flagged')->json('data.rows'));
        $unread = $this->as($this->rafiq)->getJson('/api/v1/mail/messages?filter=unread')->json('data.rows');
        $this->assertCount(34, $unread); // the odd-numbered orders and the Bangla notice
        $this->assertSame([false], array_values(array_unique(array_column($unread, 'is_read'))));
    }

    public function test_opening_a_mail_reads_it_and_shows_it_cleaned_with_its_own_pictures_and_thread(): void
    {
        $po = $this->mail($this->merch, 'inbox', 'PO 4512 revised', ['read' => false, 'thread' => 'po-4512',
            'html' => '<p onclick="x()">Dear team <img src="cid:logo@ca"> <img src="https://track.example/p.gif"></p><script>alert(1)</script>']);
        $this->mail($this->merch, 'inbox', 'RE: PO 4512 revised', ['thread' => 'po-4512', 'at' => now()->subDay(), 'read' => false]);
        $logo = MailAttachment::query()->create(['company_id' => $this->delta->id, 'mail_message_id' => $po->id, 'section' => '2', 'filename' => 'logo.png', 'mime' => 'image/png',
            'size' => 10, 'content_id' => 'logo@ca', 'is_inline' => true, 'state' => 'STORED', 'stored_path' => 'mail/t/logo.png', 'stored_size' => 4, 'stored_at' => now()]);
        Storage::disk('local')->put($logo->stored_path, "\x89PNG");

        $res = $this->as($this->rafiq)->getJson("/api/v1/mail/messages/{$po->id}")->assertOk();
        $this->assertStringContainsString('src="data:image/png;base64,'.base64_encode("\x89PNG").'"', $res->json('data.html'));
        $this->assertStringNotContainsString('script', $res->json('data.html'));
        $this->assertStringNotContainsString('onclick', $res->json('data.html'));
        $this->assertSame(1, $res->json('data.blocked_images'));
        $this->assertSame([], $res->json('data.attachments')); // an inline picture is not an attachment
        $this->assertSame(['RE: PO 4512 revised'], array_column($res->json('data.thread'), 'subject'));
        $this->assertTrue($po->fresh()->is_read);
        $this->assertSame(['SEEN'], MailPendingAction::query()->where('mail_message_id', $po->id)->pluck('action')->all());
        $this->assertSame(1, MailboxFolder::query()->find($po->mail_folder_id)->local_unread); // the reply is still unread

        $shown = $this->as($this->rafiq)->getJson("/api/v1/mail/messages/{$po->id}?images=1")->assertOk();
        $this->assertSame(0, $shown->json('data.blocked_images'));
        $this->assertNotNull($this->merch->fresh()->opened_at);
    }

    public function test_read_flag_move_and_delete_act_here_and_wait_for_the_server(): void
    {
        $a = $this->mail($this->merch, 'inbox', 'A', ['read' => false]);
        $b = $this->mail($this->merch, 'inbox', 'B', ['read' => true]);

        // Read, then unread again before the server heard: the two cancel out.
        $this->as($this->rafiq)->postJson('/api/v1/mail/messages/flags', ['ids' => [$a->id], 'read' => true])->assertOk();
        $this->as($this->rafiq)->postJson('/api/v1/mail/messages/flags', ['ids' => [$a->id], 'read' => false])->assertOk();
        $this->assertSame(['UNSEEN'], MailPendingAction::query()->where('mail_message_id', $a->id)->pluck('action')->all());
        $this->as($this->rafiq)->postJson('/api/v1/mail/messages/flags', ['ids' => [$a->id, $b->id], 'flagged' => true])->assertOk();
        $this->assertTrue($b->fresh()->is_flagged);

        // Delete: to Deleted Items, gone from the list at once, waiting for the server.
        $this->as($this->rafiq)->postJson('/api/v1/mail/messages/move', ['ids' => [$b->id], 'to' => 'trash'])->assertOk();
        $this->assertNotNull($b->fresh()->hidden_at);
        $trash = MailboxFolder::query()->where('mail_account_id', $this->merch->id)->where('kind', 'trash')->firstOrFail();
        $this->assertSame(['MOVE', $trash->path], [MailPendingAction::query()->where('mail_message_id', $b->id)->where('action', 'MOVE')->value('action'),
            MailPendingAction::query()->where('mail_message_id', $b->id)->where('action', 'MOVE')->value('target_path')]);
        $this->assertNotContains('B', array_column($this->as($this->rafiq)->getJson('/api/v1/mail/messages')->json('data.rows'), 'subject'));
        $this->as($this->rafiq)->getJson("/api/v1/mail/messages/{$b->id}")->assertNotFound();

        // From Deleted Items: gone for good. No Junk folder: told so.
        $c = $this->mail($this->merch, 'trash', 'Old', []);
        $this->as($this->rafiq)->postJson('/api/v1/mail/messages/move', ['ids' => [$c->id], 'to' => 'trash'])->assertOk();
        $this->assertSame('DELETE', MailPendingAction::query()->where('mail_message_id', $c->id)->value('action'));
        $this->as($this->rafiq)->postJson('/api/v1/mail/messages/move', ['ids' => [$a->id], 'to' => 'junk'])->assertUnprocessable()->assertJsonValidationErrors('to');
    }

    public function test_levels_are_ones_own(): void
    {
        $id = $this->as($this->rafiq)->postJson('/api/v1/mail/levels', ['name' => 'Merch', 'account_ids' => [$this->merch->id]])->assertCreated()->json('data.id');
        $this->as($this->rafiq)->postJson('/api/v1/mail/levels', ['name' => 'Merch'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->as($this->nadia)->postJson('/api/v1/mail/levels', ['name' => 'Merch'])->assertCreated(); // her own Merch
        $this->as($this->nadia)->patchJson("/api/v1/mail/levels/{$id}", ['name' => 'Mine'])->assertNotFound();
        $this->as($this->rafiq)->patchJson("/api/v1/mail/levels/{$id}", ['name' => 'Merchandising', 'account_ids' => [$this->merch->id, $this->accounts->id]])->assertOk();
        $level = collect($this->as($this->rafiq)->getJson('/api/v1/mail/workspace')->json('data.levels'))->firstWhere('id', $id);
        $this->assertSame(['Merchandising', 2], [$level['name'], count($level['account_ids'])]);
        $this->as($this->rafiq)->deleteJson("/api/v1/mail/levels/{$id}")->assertOk();
        $this->assertCount(0, $this->as($this->rafiq)->getJson('/api/v1/mail/workspace')->json('data.levels'));
    }

    public function test_attachments_download_and_only_pictures_and_pdf_open_in_the_browser(): void
    {
        $m = $this->mail($this->merch, 'inbox', 'Files', []);
        $pdf = $this->attachment($m, 'PO 4512.pdf', 'application/pdf', '%PDF-1.4');
        $page = $this->attachment($m, 'page.html', 'text/html', '<script>alert(1)</script>');

        $res = $this->as($this->rafiq)->get("/api/v1/mail/attachments/{$pdf->id}?inline=1")->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline;', $res->headers->get('Content-Disposition'));

        $html = $this->as($this->rafiq)->get("/api/v1/mail/attachments/{$page->id}?inline=1")->assertOk();
        $this->assertSame('application/octet-stream', $html->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment;', $html->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $html->headers->get('X-Content-Type-Options'));

        $this->as($this->nadia)->get("/api/v1/mail/attachments/{$pdf->id}")->assertNotFound();
    }

    // ---- helpers ---------------------------------------------------------

    /** @param list<User> $people */
    private function mailbox(MailHost $host, string $email, array $people): MailAccount
    {
        $account = MailAccount::query()->create(['company_id' => $this->delta->id, 'mail_host_id' => $host->id, 'email' => $email, 'login' => $email, 'password' => 'x', 'sync_enabled' => false]);
        foreach (['inbox' => 'INBOX', 'sent' => 'Sent', 'trash' => 'Trash'] as $kind => $path) {
            MailboxFolder::query()->create(['company_id' => $this->delta->id, 'mail_account_id' => $account->id, 'path' => $path, 'name' => $path, 'kind' => $kind,
                'sort' => MailboxFolder::SORT[$kind], 'last_uid' => 0]);
        }
        foreach ($people as $p) {
            MailAccountUser::query()->create(['company_id' => $this->delta->id, 'mail_account_id' => $account->id, 'user_id' => $p->id, 'can_send' => true]);
        }

        return $account;
    }

    /** @param array<string, mixed> $o */
    private function mail(MailAccount $account, string $kind, string $subject, array $o): MailMessage
    {
        $folder = MailboxFolder::query()->where('mail_account_id', $account->id)->where('kind', $kind)->firstOrFail();
        $uid = (int) $folder->last_uid + 1;
        $folder->forceFill(['last_uid' => $uid])->save();
        $html = null;
        if (isset($o['html'])) {
            $html = "mail/t/{$uid}-".Str::random(6).'.html.gz';
            Storage::disk('local')->put($html, gzencode($o['html']));
        }
        $m = new MailMessage;
        $m->forceFill([
            'company_id' => $this->delta->id, 'mail_account_id' => $account->id, 'mail_folder_id' => $folder->id, 'uid' => $uid, 'subject' => $subject,
            'from_name' => 'Rafiq Hasan', 'from_email' => 'rafiq@ca.test', 'to' => [['name' => null, 'email' => $account->email]],
            'received_at' => $o['at'] ?? now(), 'is_read' => $o['read'] ?? true, 'is_flagged' => $o['flagged'] ?? false,
            'thread_key' => sha1($o['thread'] ?? Str::random()), 'text_body' => $o['text'] ?? $subject.' body', 'preview' => $o['text'] ?? $subject, 'html_file' => $html,
        ])->save();
        \App\Modules\Mail\Support\FolderCounts::recount([$folder->id]);

        return $m;
    }

    private function attachment(MailMessage $m, string $name, string $mime, string $bytes): MailAttachment
    {
        $a = MailAttachment::query()->create(['company_id' => $this->delta->id, 'mail_message_id' => $m->id, 'section' => '2', 'filename' => $name, 'mime' => $mime,
            'size' => strlen($bytes), 'state' => 'STORED', 'stored_path' => 'mail/t/'.Str::random(8), 'stored_size' => strlen($bytes), 'stored_at' => now()]);
        Storage::disk('local')->put($a->stored_path, $bytes);

        return $a;
    }

    private function as(User $user): static
    {
        $this->flushHeaders();

        return $this->withToken(app(IssueApiToken::class)->forUser($user, $this->delta->id, 'Test token')['plain']);
    }
}
