<?php

declare(strict_types=1);

namespace App\Modules\Mail\Sync;

use App\Modules\Mail\Imap\BodyParts;
use App\Modules\Mail\Imap\ImapConnection;
use App\Modules\Mail\Imap\Mime;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailAttachment;
use App\Modules\Mail\Models\MailboxFolder;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Mail\Support\MailStorage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Brings mails in from an open, EXAMINEd folder and keeps their files
 * (Mail, AnnotechERP 40, step 2):
 *
 *  - the list data from one FETCH of ENVELOPE, flags, size and BODYSTRUCTURE —
 *    never the whole mail, so a 48 MB attachment costs nothing here;
 *  - then only the text parts (up to `body_limit` each): the HTML as a gzip
 *    file, the plain text in the row for search and the preview;
 *  - attachments listed by section; those up to the mailbox's auto-download
 *    size are queued and fetched straight to disk by `downloadQueued`.
 */
class MessageStore
{
    private const DISK = 'local';

    /**
     * `$keep`: kept here whatever the server's keep mode — a copy made here
     * (a POP3 mailbox's sent mail) is on no mail server to come from later.
     *
     * @param  list<int>  $uids
     * @return int how many were new
     */
    public function import(ImapConnection $imap, MailAccount $account, MailboxFolder $folder, array $uids, bool $keep = false): int
    {
        $known = MailMessage::query()->where('mail_folder_id', $folder->id)->whereIn('uid', $uids)->pluck('uid')->flip();
        $todo = array_values(array_filter($uids, static fn (int $u): bool => ! $known->has($u)));
        $new = 0;
        foreach (array_chunk($todo, max(1, (int) config('webmail.fetch_chunk', 50))) as $chunk) {
            $rows = $imap->command('UID FETCH '.implode(',', $chunk).' (UID FLAGS INTERNALDATE RFC822.SIZE ENVELOPE BODYSTRUCTURE BODY.PEEK[HEADER.FIELDS (REFERENCES)])');
            foreach ($rows as $values) {
                $data = self::fetchData($values);
                if ($data === null || ! isset($data['UID'])) {
                    continue;
                }
                $this->store($imap, $account, $folder, $data, $keep);
                $new++;
            }
        }

        return $new;
    }

    /**
     * Flags of the given range, as the server holds them now: uid => [seen, flagged, answered, draft].
     *
     * @return array<int, array{0: bool, 1: bool, 2: bool, 3: bool}>
     */
    public function flags(ImapConnection $imap, string $set): array
    {
        $out = [];
        foreach ($imap->command('UID FETCH '.$set.' (UID FLAGS)') as $values) {
            $data = self::fetchData($values);
            if ($data !== null && isset($data['UID'])) {
                $out[(int) $data['UID']] = self::flagState($data['FLAGS'] ?? []);
            }
        }

        return $out;
    }

    /** Removes mails the server no longer has, with their files. */
    public function forget(Collection $messages): int
    {
        $ids = $messages->pluck('id')->all();
        if ($ids === []) {
            return 0;
        }
        $disk = Storage::disk(self::DISK);
        foreach (MailAttachment::query()->whereIn('mail_message_id', $ids)->whereNotNull('stored_path')->pluck('stored_path') as $path) {
            $disk->delete($path);
        }
        foreach ($messages->pluck('html_file')->filter() as $path) {
            $disk->delete($path);
        }
        MailMessage::query()->whereIn('id', $ids)->delete();

        return count($ids);
    }

    /**
     * Fetches queued attachments of this folder straight to disk until the
     * deadline; what is left stays queued for the next run.
     */
    public function downloadQueued(ImapConnection $imap, MailboxFolder $folder, float $deadline): int
    {
        // At the company's storage limit nothing more comes in by itself; a click still opens it from the server.
        if (MailStorage::full((string) $folder->company_id)) {
            return 0;
        }
        $done = 0;
        $queued = MailAttachment::query()->where('state', 'QUEUED')
            ->whereHas('message', fn ($q) => $q->where('mail_folder_id', $folder->id))
            ->with('message:id,uid,mail_account_id')->orderBy('created_at')->limit(200)->get();
        foreach ($queued as $attachment) {
            if (microtime(true) > $deadline) {
                break;
            }
            $this->download($imap, $attachment);
            $done++;
        }

        return $done;
    }

    /** One attachment from the open folder to disk, decoded on the way; the raw form never sits in memory. */
    public function download(ImapConnection $imap, MailAttachment $attachment): void
    {
        $disk = Storage::disk(self::DISK);
        $path = sprintf('mail/%s/att/%s/%s', $attachment->company_id, now()->format('Y/m'), $attachment->id);
        $disk->makeDirectory(dirname($path));
        $raw = tempnam(sys_get_temp_dir(), 'mailatt');
        $out = fopen($raw, 'wb');
        try {
            $rows = $imap->commandToSink(
                'UID FETCH '.$attachment->message->uid.' (UID BODY.PEEK['.$attachment->section.'])',
                static function (string $chunk) use ($out): void {
                    fwrite($out, $chunk);
                },
            );
            foreach ($rows as $values) {
                $data = self::fetchData($values);
                $value = $data['BODY['.$attachment->section.']'] ?? null;
                if (is_string($value)) {
                    fwrite($out, $value); // small: it came in the answer itself
                }
            }
            fclose($out);
            $out = null;

            $target = fopen($disk->path($path), 'wb');
            $in = fopen($raw, 'rb');
            $filter = match ($attachment->encoding) {
                'base64' => 'convert.base64-decode',
                'quoted-printable' => 'convert.quoted-printable-decode',
                default => null,
            };
            if ($filter !== null) {
                // base64 across lines: the filter needs the line breaks out of the way.
                stream_filter_append($in, $filter, STREAM_FILTER_READ, $filter === 'convert.base64-decode' ? [] : ['line-break-chars' => "\r\n"]);
            }
            stream_copy_to_stream($in, $target);
            fclose($in);
            fclose($target);

            $attachment->forceFill(['state' => 'STORED', 'stored_path' => $path, 'stored_size' => (int) filesize($disk->path($path)), 'stored_at' => now(), 'last_error' => null])->save();
        } catch (RuntimeException $e) {
            $attachment->forceFill(['state' => 'FAILED', 'last_error' => $e->getMessage()])->save();
            $disk->delete($path);
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }
            @unlink($raw);
        }
    }

    /** @param array<string, mixed> $data one FETCH answer */
    private function store(ImapConnection $imap, MailAccount $account, MailboxFolder $folder, array $data, bool $keep = false): void
    {
        $uid = (int) $data['UID'];
        $env = is_array($data['ENVELOPE'] ?? null) ? $data['ENVELOPE'] : [];
        $parts = is_array($data['BODYSTRUCTURE'] ?? null) ? BodyParts::of($data['BODYSTRUCTURE']) : ['text' => null, 'html' => null, 'attachments' => []];
        [$seen, $flagged, $answered, $draft] = self::flagState($data['FLAGS'] ?? []);

        $from = Mime::addresses($env[2] ?? null)[0] ?? null;
        $messageId = isset($env[9]) ? trim((string) $env[9]) : null;
        $inReplyTo = isset($env[8]) ? trim((string) $env[8]) : null;
        $references = self::references($data);
        $threadRoot = self::ids($references)[0] ?? ($inReplyTo ?: null) ?? $messageId;

        // Under LIST (user, 2026-12-21) only the start of the text is read, for the preview; nothing of it is kept.
        $listOnly = ! $keep && ($account->host?->keepsList() ?? false);
        [$text, $html, $truncated] = $this->bodies($imap, $uid, $parts, $listOnly ? 8192 : null);

        $id = (string) Str::ulid();
        $htmlFile = null;
        if ($listOnly) {
            $text = $text ?? ($html !== null ? Mime::textOf($html) : '');
            $html = null;
            $truncated = false;
        }
        if ($html !== null && $html !== '') {
            $htmlFile = sprintf('mail/%s/body/%s/%s.html.gz', $account->company_id, now()->format('Y/m'), $id);
            Storage::disk(self::DISK)->put($htmlFile, (string) gzencode($html, 6));
        }
        $text ??= $html !== null ? Mime::textOf($html) : '';

        $limitBytes = $keep ? PHP_INT_MAX : ($listOnly ? 0 : max(0, (int) $account->auto_download_mb) * 1024 * 1024);
        $where = fn (?array $p): ?array => $p === null ? null : ['section' => $p['section'], 'encoding' => $p['encoding'], 'charset' => $p['charset'], 'size' => $p['size']];
        $bodyParts = ['text' => $where($parts['text']), 'html' => $where($parts['html'])];
        DB::transaction(function () use ($id, $account, $folder, $uid, $env, $from, $messageId, $inReplyTo, $references, $threadRoot, $data, $seen, $flagged, $answered, $draft, $parts, $text, $htmlFile, $truncated, $limitBytes, $listOnly, $bodyParts): void {
            $message = new MailMessage;
            $message->forceFill([
                'id' => $id, 'company_id' => $account->company_id, 'mail_account_id' => $account->id, 'mail_folder_id' => $folder->id, 'uid' => $uid,
                'message_id' => $messageId ? mb_substr($messageId, 0, 500) : null, 'in_reply_to' => $inReplyTo ? mb_substr($inReplyTo, 0, 500) : null,
                'references' => $references, 'thread_key' => $threadRoot ? sha1(strtolower($threadRoot)) : sha1($id),
                'subject' => Mime::words(isset($env[1]) ? (string) $env[1] : null),
                'from_name' => $from['name'] ?? null, 'from_email' => $from['email'] ?? null,
                'to' => Mime::addresses($env[5] ?? null), 'cc' => Mime::addresses($env[6] ?? null), 'bcc' => Mime::addresses($env[7] ?? null),
                'reply_to' => Mime::addresses($env[4] ?? null),
                'sent_at' => Mime::date(isset($env[0]) ? (string) $env[0] : null), 'received_at' => Mime::date(isset($data['INTERNALDATE']) ? (string) $data['INTERNALDATE'] : null),
                'size' => (int) ($data['RFC822.SIZE'] ?? 0), 'is_read' => $seen, 'is_flagged' => $flagged, 'is_answered' => $answered, 'is_draft' => $draft,
                'has_attachments' => collect($parts['attachments'])->contains(fn (array $a): bool => ! $a['is_inline']),
                'preview' => Mime::preview($text), 'text_body' => $listOnly ? null : $text, 'html_file' => $htmlFile, 'body_truncated' => $truncated,
                'body_parts' => $bodyParts,
            ])->save();

            foreach ($parts['attachments'] as $part) {
                // base64 grows a file by a third: compare the file's own size with the limit.
                $fileSize = $part['encoding'] === 'base64' ? intdiv($part['size'] * 3, 4) : $part['size'];
                MailAttachment::query()->create([
                    'company_id' => $account->company_id, 'mail_message_id' => $id, 'section' => $part['section'],
                    'filename' => $part['filename'] !== null ? mb_substr($part['filename'], 0, 255) : null, 'mime' => mb_substr($part['mime'], 0, 160),
                    'encoding' => $part['encoding'], 'size' => $part['size'], 'content_id' => $part['content_id'] ? mb_substr($part['content_id'], 0, 255) : null,
                    'is_inline' => $part['is_inline'], 'state' => $limitBytes > 0 && $fileSize <= $limitBytes ? 'QUEUED' : 'REMOTE',
                ]);
            }
        });
    }

    /**
     * The text parts, each up to `body_limit` bytes (a partial fetch).
     *
     * @param  array{text: ?array<string, mixed>, html: ?array<string, mixed>, attachments: list<array<string, mixed>>}  $parts
     * @return array{0: ?string, 1: ?string, 2: bool}
     */
    public function bodies(ImapConnection $imap, int $uid, array $parts, ?int $limit = null): array
    {
        $limit ??= (int) config('webmail.body_limit', 2097152);
        $items = [];
        foreach (['text', 'html'] as $kind) {
            if ($parts[$kind] !== null) {
                $items[] = 'BODY.PEEK['.$parts[$kind]['section'].']<0.'.$limit.'>';
            }
        }
        if ($items === []) {
            return [null, null, false];
        }
        $got = [];
        foreach ($imap->command('UID FETCH '.$uid.' (UID '.implode(' ', $items).')') as $values) {
            $data = self::fetchData($values);
            foreach ((array) $data as $key => $value) {
                if (is_string($value) && preg_match('/^BODY\[([0-9.]+)\]/', (string) $key, $m)) {
                    $got[$m[1]] = $value;
                }
            }
        }
        $truncated = false;
        $read = function (?array $part) use ($got, $limit, &$truncated): ?string {
            if ($part === null || ! isset($got[$part['section']])) {
                return null;
            }
            if ($part['size'] > $limit) {
                $truncated = true;
            }

            return Mime::utf8(Mime::transfer($got[$part['section']], $part['encoding']), $part['charset']);
        };

        return [$read($parts['text']), $read($parts['html']), $truncated];
    }

    /** One small part of a mail (an inline picture), decoded, in memory — for a part the ERP server does not keep. */
    public function section(ImapConnection $imap, int $uid, string $section, ?string $encoding): ?string
    {
        foreach ($imap->command('UID FETCH '.$uid.' (UID BODY.PEEK['.$section.'])') as $values) {
            $value = self::fetchData($values)['BODY['.$section.']'] ?? null;
            if (is_string($value)) {
                return Mime::transfer($value, (string) $encoding);
            }
        }

        return null;
    }

    /** "* 12 FETCH (KEY value KEY value …)" → [KEY => value]. */
    public static function fetchData(array $values): ?array
    {
        if (strtoupper((string) ($values[1] ?? '')) !== 'FETCH' || ! is_array($values[2] ?? null)) {
            return null;
        }
        $out = [];
        $list = $values[2];
        for ($i = 0; $i + 1 < count($list); $i += 2) {
            $out[strtoupper((string) $list[$i])] = $list[$i + 1];
        }

        return $out;
    }

    /** @return array{0: bool, 1: bool, 2: bool, 3: bool} seen, flagged, answered, draft */
    public static function flagState(mixed $flags): array
    {
        $flags = array_map(static fn ($f): string => strtolower((string) $f), is_array($flags) ? $flags : []);

        return [in_array('\\seen', $flags, true), in_array('\\flagged', $flags, true), in_array('\\answered', $flags, true), in_array('\\draft', $flags, true)];
    }

    /** @param array<string, mixed> $data */
    private static function references(array $data): ?string
    {
        foreach ($data as $key => $value) {
            if (str_starts_with((string) $key, 'BODY[HEADER.FIELDS') && is_string($value)) {
                $line = trim(preg_replace('/\R[ \t]+/u', ' ', $value) ?? $value);
                $line = trim((string) preg_replace('/^References:\s*/i', '', $line));

                return $line !== '' ? $line : null;
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function ids(?string $references): array
    {
        preg_match_all('/<[^>]+>/', (string) $references, $m);

        return $m[0];
    }
}
