<?php

declare(strict_types=1);

namespace App\Modules\Mail\Support;

use App\Modules\Mail\Imap\ImapConnection;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailboxFolder;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Mail\Sync\MessageStore;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * A mail's text, as the person opens it (Mail, AnnotechERP 40). Kept here
 * (a mail server set to ALL, or brought in before LIST) it is read from our
 * disk; otherwise it comes from the mail server now — one connection for
 * many mails, folder by folder — and is not kept: the browser keeps it on
 * the person's PC (user, 2026-12-21). The pictures inside a mail (cid:) come
 * along as data, up to 2 MB each.
 */
final class MailBodies
{
    private const INLINE_MAX = 2 * 1048576;

    public function __construct(private readonly MessageStore $store) {}

    /**
     * @param  Collection<int, MailMessage>  $messages  with `attachments` loaded
     * @return array<string, array{html: ?string, text: string, truncated: bool, inline: array<string, string>}> by mail id; a mail the server could not give is left out
     */
    public function contents(Collection $messages): array
    {
        $out = [];
        $remote = collect();
        foreach ($messages as $m) {
            if (($m->html_file && Storage::disk('local')->exists($m->html_file)) || $m->getRawOriginal('text_body') !== null) {
                $out[$m->id] = $this->kept($m);
            } else {
                $remote->push($m);
            }
        }
        foreach ($remote->groupBy('mail_account_id') as $accountId => $mails) {
            $account = MailAccount::query()->with('host')->find($accountId);
            if ($account === null || $account->host === null) {
                continue;
            }
            $imap = MailConnections::for($account);
            try {
                $imap->open($account->host->incomingFor($account));
                foreach ($mails->groupBy('mail_folder_id') as $folderId => $inFolder) {
                    $folder = MailboxFolder::query()->find($folderId);
                    if ($folder === null) {
                        continue;
                    }
                    $imap->command('EXAMINE '.$imap->quote($folder->path));
                    foreach ($inFolder as $m) {
                        try {
                            $out[$m->id] = $this->fetched($imap, $m);
                        } catch (Throwable) {
                            if (! $imap->isOpen()) {
                                throw new MailConnectionFailed('unreachable', 'The mail server closed the connection.');
                            }
                        }
                    }
                }
            } catch (Throwable) {
                // Whatever was got is given; the rest is "not available just now".
            } finally {
                $imap->close();
            }
        }

        return $out;
    }

    /** @return array{html: ?string, text: string, truncated: bool, inline: array<string, string>} */
    private function kept(MailMessage $m): array
    {
        $inline = [];
        foreach ($m->attachments as $a) {
            if ($a->content_id && $a->state === 'STORED' && $a->stored_path && str_starts_with((string) $a->mime, 'image/') && ($a->stored_size ?? 0) < self::INLINE_MAX) {
                $inline[$a->content_id] = 'data:'.$a->mime.';base64,'.base64_encode((string) Storage::disk('local')->get($a->stored_path));
            }
        }
        $html = $m->html_file && Storage::disk('local')->exists($m->html_file) ? (string) gzdecode((string) Storage::disk('local')->get($m->html_file)) : null;

        return ['html' => $html, 'text' => (string) MailMessage::query()->whereKey($m->id)->value('text_body'), 'truncated' => (bool) $m->body_truncated, 'inline' => $inline];
    }

    /** @return array{html: ?string, text: string, truncated: bool, inline: array<string, string>} */
    private function fetched(ImapConnection $imap, MailMessage $m): array
    {
        $parts = (array) ($m->body_parts ?? []);
        $parts = ['text' => $parts['text'] ?? null, 'html' => $parts['html'] ?? null, 'attachments' => []];
        [$text, $html, $truncated] = $this->store->bodies($imap, (int) $m->uid, $parts);
        $inline = [];
        foreach ($m->attachments as $a) {
            if ($a->content_id && str_starts_with((string) $a->mime, 'image/') && (int) $a->size < self::INLINE_MAX * 1.4) {
                $bytes = $this->store->section($imap, (int) $m->uid, (string) $a->section, $a->encoding);
                if ($bytes !== null && strlen($bytes) < self::INLINE_MAX) {
                    $inline[$a->content_id] = 'data:'.$a->mime.';base64,'.base64_encode($bytes);
                }
            }
        }

        return ['html' => $html, 'text' => (string) ($text ?? ($html !== null ? '' : '')), 'truncated' => $truncated, 'inline' => $inline];
    }
}
