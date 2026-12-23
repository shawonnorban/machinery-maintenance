<?php

declare(strict_types=1);

namespace App\Modules\Mail\Send;

use App\Modules\Mail\Imap\Mime;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailAttachment;
use App\Modules\Mail\Models\MailboxFolder;
use App\Modules\Mail\Models\MailOutgoing;
use App\Modules\Mail\Models\MailSharedFile;
use App\Modules\Mail\Models\MailUpload;
use App\Modules\Mail\Support\MailConnections;
use App\Modules\Mail\Support\MailHtml;
use App\Modules\Mail\Sync\MessageStore;
use App\Modules\Tenancy\Models\Company;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Builds the mail to send from what was written (Mail, AnnotechERP 40, step 4;
 * plan 40/01 §3.3):
 *
 *  - From the mailbox (its display name), To / Cc / Bcc, the subject;
 *  - the body cleaned the same way incoming mail is (pasted content can carry
 *    script), then the footer — the company's name unless set otherwise
 *    (user, 2026-12-05) — and a plain-text twin;
 *  - a reply's In-Reply-To and References, so the thread holds together;
 *  - the files: what was attached, and on a forward the original's attachments
 *    (fetched from the server if not kept here). Past what the server takes
 *    (its SIZE, or the server's "files past N MB go as a link", 20 unless set),
 *    the biggest go as links that stop working after 30 days.
 */
class OutgoingComposer
{
    public function __construct(private readonly MessageStore $store) {}

    public function build(MailOutgoing $out): Email
    {
        $account = $out->account()->with('host')->firstOrFail();
        $email = (new Email)
            ->from(new Address($account->email, (string) ($account->display_name ?? '')))
            ->subject((string) ($out->subject ?? ''));
        foreach (['to' => 'addTo', 'cc' => 'addCc', 'bcc' => 'addBcc'] as $field => $add) {
            foreach ($out->getAttribute($field) ?? [] as $a) {
                $email->{$add}(new Address((string) $a['email'], (string) ($a['name'] ?? '')));
            }
        }

        $domain = Str::after($account->email, '@') ?: 'annotech.local';
        $messageId = $out->message_id ?: Str::lower((string) Str::ulid()).'@'.$domain;
        $out->forceFill(['message_id' => $messageId])->save();
        $email->getHeaders()->addIdHeader('Message-ID', $messageId);
        if ($out->in_reply_to) {
            $email->getHeaders()->addIdHeader('In-Reply-To', trim($out->in_reply_to, '<> '));
            $refs = array_filter(array_map(static fn (string $r): string => trim($r, '<> '), preg_split('/\s+/', (string) $out->references) ?: []));
            if ($refs !== []) {
                $email->getHeaders()->addIdHeader('References', array_values($refs));
            }
        }

        [$files, $links] = $this->files($out, $account);
        $html = MailHtml::clean((string) $out->html, [], remote: true)['html'];
        $html .= $this->linksHtml($links).$this->footerHtml($account);
        $html = self::inlinePictures($email, $html);
        $email->html('<!doctype html><html><body style="font-family:Calibri,Segoe UI,sans-serif;font-size:14px">'.$html.'</body></html>');
        $email->text(Mime::textOf($html));
        foreach ($files as $f) {
            $email->attachFromPath(Storage::disk('local')->path($f['path']), $f['name'], $f['mime'] ?: 'application/octet-stream');
        }

        return $email;
    }

    /**
     * The pictures put in with the editor (a signature's logo, a pasted
     * screenshot) come as data: URIs, which Outlook and Gmail do not show:
     * each goes along as an inline part and the mail points at it (cid:), as
     * Outlook itself sends them. The same picture twice goes once.
     */
    public static function inlinePictures(Email $email, string $html): string
    {
        $n = 0;
        $seen = [];

        return preg_replace_callback('#(<img\b[^>]*?\bsrc=)(["\'])data:image/(png|jpe?g|gif|webp);base64,([A-Za-z0-9+/=\s]++)\2#i', function (array $m) use ($email, &$n, &$seen): string {
            $bytes = base64_decode((string) preg_replace('/\s+/', '', $m[4]), true);
            if ($bytes === false || $bytes === '') {
                return $m[0];
            }
            $key = md5($bytes);
            if (! isset($seen[$key])) {
                $type = strtolower($m[3]) === 'jpg' ? 'jpeg' : strtolower($m[3]);
                $seen[$key] = 'picture'.(++$n).'.'.($type === 'jpeg' ? 'jpg' : $type);
                $email->embed($bytes, $seen[$key], 'image/'.$type);
            }

            return $m[1].$m[2].'cid:'.$seen[$key].$m[2];
        }, $html) ?? $html;
    }

    /**
     * The files to attach and the ones to send as links.
     *
     * @return array{0: list<array{name: string, mime: ?string, size: int, path: string}>, 1: list<MailSharedFile>}
     */
    private function files(MailOutgoing $out, MailAccount $account): array
    {
        // A try again after a failure builds the links anew: none of the old ones went out.
        MailSharedFile::query()->where('mail_outgoing_id', $out->id)->delete();
        $files = [];
        foreach (MailUpload::query()->whereIn('id', $out->upload_ids ?? [])->where('user_id', $out->user_id)->get() as $u) {
            $files[] = ['name' => $u->filename, 'mime' => $u->mime, 'size' => $u->size, 'path' => $u->path];
        }
        foreach ($this->forwarded($out, $account) as $a) {
            $files[] = ['name' => (string) $a->filename, 'mime' => $a->mime, 'size' => (int) $a->stored_size, 'path' => (string) $a->stored_path];
        }

        $host = $account->host;
        $limit = max(1, (int) $host->link_over_mb) * 1048576;
        if ($host->smtp_size_limit) {
            // base64 grows a file by a third, and the text and headers need room too.
            $limit = min($limit, (int) floor($host->smtp_size_limit * 0.7));
        }
        usort($files, static fn (array $a, array $b): int => $b['size'] <=> $a['size']);
        $total = array_sum(array_column($files, 'size'));
        $links = [];
        // The biggest go as links first, until what is left fits.
        while ($files !== [] && $total > $limit) {
            $f = array_shift($files);
            $total -= $f['size'];
            $links[] = MailSharedFile::query()->create([
                'company_id' => $out->company_id, 'mail_outgoing_id' => $out->id, 'filename' => $f['name'], 'mime' => $f['mime'], 'size' => $f['size'],
                'path' => $f['path'], 'expires_at' => now()->addDays(30),
            ]);
        }

        return [$files, $links];
    }

    /**
     * A forward's original attachments, brought from the server first when not kept here.
     *
     * @return list<MailAttachment>
     */
    private function forwarded(MailOutgoing $out, MailAccount $account): array
    {
        $ids = $out->forward_attachment_ids ?? [];
        if ($ids === [] || $out->source_message_id === null) {
            return [];
        }
        $attachments = MailAttachment::query()->where('mail_message_id', $out->source_message_id)->whereIn('id', $ids)->with('message')->get();
        $missing = $attachments->filter(fn (MailAttachment $a): bool => $a->state !== 'STORED' || ! $a->stored_path || ! Storage::disk('local')->exists($a->stored_path));
        if ($missing->isNotEmpty()) {
            $source = $missing->first()->message;
            $folder = MailboxFolder::query()->find($source->mail_folder_id);
            $sourceAccount = MailAccount::query()->with('host')->find($source->mail_account_id);
            $imap = MailConnections::for($sourceAccount);
            try {
                $imap->open($sourceAccount->host->incomingFor($sourceAccount));
                $imap->command('EXAMINE '.$imap->quote((string) $folder?->path));
                foreach ($missing as $a) {
                    $this->store->download($imap, $a);
                }
            } catch (Throwable $e) {
                throw new \RuntimeException('The forwarded attachments could not be brought from the mail server: '.$e->getMessage(), 0, $e);
            } finally {
                $imap->close();
            }
        }

        return $attachments->map->fresh()->filter(fn (?MailAttachment $a): bool => $a !== null && $a->state === 'STORED')->values()->all();
    }

    /** @param list<MailSharedFile> $links */
    private function linksHtml(array $links): string
    {
        if ($links === []) {
            return '';
        }
        $rows = '';
        foreach ($links as $l) {
            $url = URL::temporarySignedRoute('api.v1.public.mail.shared', $l->expires_at, ['id' => $l->id]);
            $rows .= '<li><a href="'.e($url).'">'.e($l->filename).'</a> ('.self::size($l->size).')</li>';
        }

        return '<div style="margin-top:16px;padding:8px 12px;border:1px solid #cbd5e1;background:#f8fafc;font-size:13px">'
            .'<b>'.e(__('mail.send.links_title')).'</b><ul style="margin:6px 0 0;padding-left:18px">'.$rows.'</ul>'
            .'<div style="color:#64748b;margin-top:4px">'.e(__('mail.send.links_note', ['date' => $links[0]->expires_at->format('j M Y')])).'</div></div>';
    }

    private function footerHtml(MailAccount $account): string
    {
        $host = $account->host;
        if (! $host->footer_enabled) {
            return '';
        }
        $text = trim((string) $host->footer_text) ?: (string) Company::query()->whereKey($account->company_id)->value('name');

        return $text === '' ? '' : '<p style="margin-top:18px;color:#64748b;font-size:12px">— '.e($text).'</p>';
    }

    private static function size(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576, 1).' MB' : max(1, (int) round($bytes / 1024)).' KB';
    }
}
