<?php

declare(strict_types=1);

namespace App\Modules\Mail\Pop3;

use App\Modules\Mail\Imap\Mime;
use Carbon\CarbonImmutable;

/**
 * One whole mail as POP3 gives it (RETR), read into the shapes IMAP hands
 * over (Mail, AnnotechERP 40; user, 2026-12-23: the server is set as
 * Outlook has it, POP3 110). POP3 has no ENVELOPE, BODYSTRUCTURE or
 * sections, so they are made here from the headers and the MIME tree:
 *
 *  - envelope(): IMAP's ENVELOPE list (date, subject, from, sender,
 *    reply-to, to, cc, bcc, in-reply-to, message-id), addresses as
 *    [name, route, mailbox, host];
 *  - structure(): IMAP's BODYSTRUCTURE, so BodyParts reads it unchanged;
 *  - section("1.2"): the part's bytes as sent, numbered the way IMAP
 *    numbers them (RFC 3501 §6.4.5), so the sections kept on a mail work
 *    the same whichever way it came.
 *
 * Parts are kept as offsets into the one string, never copied, so a mail
 * with a 25 MB attachment is held once.
 */
final class RawMessage
{
    /** @var array<string, array{headers: array<string, list<string>>, start: int, end: int}> by section */
    private array $sections = [];

    /** @var array<string, list<string>> */
    private array $headers;

    /** @var array<int, mixed> */
    private array $structure;

    public function __construct(private readonly string $raw)
    {
        [$this->headers, $bodyStart] = $this->entity(0, strlen($raw));
        $this->structure = $this->node($this->headers, $bodyStart, strlen($raw), '');
    }

    public function raw(): string
    {
        return $this->raw;
    }

    public function size(): int
    {
        return strlen($this->raw);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)][0] ?? null;
    }

    /** When the mail was sent (Date), else when it arrived. */
    public function date(): ?CarbonImmutable
    {
        return Mime::date($this->header('date')) ?? $this->received();
    }

    /** When the server took it in: the newest Received line's date, else the Date header. */
    public function received(): ?CarbonImmutable
    {
        $line = $this->headers['received'][0] ?? null;
        if ($line !== null && ($at = strrpos($line, ';')) !== false) {
            $date = Mime::date(trim(substr($line, $at + 1)));
            if ($date !== null) {
                return $date;
            }
        }

        return Mime::date($this->header('date'));
    }

    /** @return array<int, mixed> */
    public function envelope(): array
    {
        $from = self::addresses($this->header('from'));

        return [
            $this->header('date'), $this->header('subject'), $from,
            self::addresses($this->header('sender')) ?? $from, self::addresses($this->header('reply-to')) ?? $from,
            self::addresses($this->header('to')), self::addresses($this->header('cc')), self::addresses($this->header('bcc')),
            $this->header('in-reply-to'), $this->header('message-id'),
        ];
    }

    /** @return array<int, mixed> */
    public function structure(): array
    {
        return $this->structure;
    }

    /** The named header lines, as IMAP's BODY[HEADER.FIELDS (…)] gives them. */
    public function headerFields(array $names): string
    {
        $out = '';
        foreach ($names as $name) {
            foreach ($this->headers[strtolower($name)] ?? [] as $value) {
                $out .= ucfirst(strtolower($name)).': '.$value."\r\n";
            }
        }

        return $out."\r\n";
    }

    /** A part's bytes as sent (still base64 or quoted-printable); null when there is no such part. */
    public function section(string $section): ?string
    {
        $part = $this->sections[$section] ?? null;

        return $part === null ? null : substr($this->raw, $part['start'], $part['end'] - $part['start']);
    }

    // ---- the MIME tree ---------------------------------------------------

    /**
     * Headers of the entity at [start, end) and where its body starts.
     *
     * @return array{0: array<string, list<string>>, 1: int}
     */
    private function entity(int $start, int $end): array
    {
        $crlf = strpos($this->raw, "\r\n\r\n", $start);
        $lf = strpos($this->raw, "\n\n", $start);
        $crlf = $crlf !== false && $crlf < $end ? $crlf : null;
        $lf = $lf !== false && $lf < $end ? $lf : null;
        if (str_starts_with(substr($this->raw, $start, 2), "\r\n")) {
            return [[], $start + 2]; // no headers at all
        }
        if (($this->raw[$start] ?? '') === "\n") {
            return [[], $start + 1];
        }
        if ($crlf === null && $lf === null) {
            return [self::headers(substr($this->raw, $start, $end - $start)), $end];
        }
        [$at, $gap] = $lf !== null && ($crlf === null || $lf < $crlf) ? [$lf, 2] : [$crlf, 4];

        return [self::headers(substr($this->raw, $start, $at - $start)), $at + $gap];
    }

    /**
     * One entity as IMAP's BODYSTRUCTURE, recording each leaf's section.
     *
     * @param  array<string, list<string>>  $headers
     * @return array<int, mixed>
     */
    private function node(array $headers, int $start, int $end, string $section): array
    {
        [$type, $subtype, $params] = self::contentType($headers['content-type'][0] ?? null);
        if ($type === 'multipart' && isset($params['boundary'])) {
            $children = [];
            $n = 0;
            foreach ($this->split($start, $end, $params['boundary']) as [$from, $to]) {
                $n++;
                [$childHeaders, $childBody] = $this->entity($from, $to);
                $children[] = $this->node($childHeaders, $childBody, $to, $section === '' ? (string) $n : $section.'.'.$n);
            }
            if ($children !== []) {
                return [...$children, strtoupper($subtype)];
            }
            [$type, $subtype, $params] = ['text', 'plain', []]; // a multipart without its parts: shown as text
        }

        $this->sections[$section === '' ? '1' : $section] = ['headers' => $headers, 'start' => $start, 'end' => $end];
        $size = $end - $start;
        $flat = [];
        foreach ($params as $key => $value) {
            if ($key !== 'boundary') {
                array_push($flat, strtoupper($key), $value);
            }
        }
        $encoding = strtoupper(trim((string) ($headers['content-transfer-encoding'][0] ?? '7BIT')));
        $id = isset($headers['content-id'][0]) ? trim($headers['content-id'][0]) : null;
        $description = $headers['content-description'][0] ?? null;
        $base = [strtoupper($type), strtoupper($subtype), $flat === [] ? null : $flat, $id, $description, $encoding, (string) $size];

        $disposition = null;
        if (isset($headers['content-disposition'][0])) {
            [$dispType, $dispParams] = self::disposition($headers['content-disposition'][0]);
            $pairs = [];
            foreach ($dispParams as $key => $value) {
                array_push($pairs, strtoupper($key), $value);
            }
            $disposition = [strtoupper($dispType), $pairs === [] ? null : $pairs];
        }
        $lines = (string) substr_count($this->raw, "\n", $start, $size);

        return match (true) {
            $type === 'text' => [...$base, $lines, null, $disposition],
            $type === 'message' && $subtype === 'rfc822' => [...$base, null, null, $lines, null, $disposition],
            default => [...$base, null, $disposition],
        };
    }

    /**
     * The parts between the boundary lines of a multipart body: [start, end)
     * each, the line break before a boundary belonging to the boundary.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function split(int $start, int $end, string $boundary): array
    {
        $marker = '--'.$boundary;
        $parts = [];
        $open = null;
        $at = $start;
        while ($at < $end && ($found = strpos($this->raw, $marker, $at)) !== false && $found < $end) {
            $lineStart = $found === $start || ($this->raw[$found - 1] ?? '') === "\n";
            if (! $lineStart) {
                $at = $found + strlen($marker);

                continue;
            }
            if ($open !== null) {
                $close = $found;
                if ($close > $open && $this->raw[$close - 1] === "\n") {
                    $close--;
                    if ($close > $open && $this->raw[$close - 1] === "\r") {
                        $close--;
                    }
                }
                $parts[] = [$open, max($open, $close)];
            }
            if (substr($this->raw, $found + strlen($marker), 2) === '--') {
                return $parts; // the closing boundary
            }
            $eol = strpos($this->raw, "\n", $found);
            if ($eol === false || $eol >= $end) {
                return $parts;
            }
            $open = $eol + 1;
            $at = $open;
        }
        if ($open !== null && $open < $end) {
            $parts[] = [$open, $end]; // no closing boundary: the last part runs to the end
        }

        return $parts;
    }

    // ---- headers ---------------------------------------------------------

    /** @return array<string, list<string>> lower-case names, folded lines joined, in order */
    private static function headers(string $block): array
    {
        $out = [];
        $name = null;
        foreach (preg_split('/\r?\n/', $block) ?: [] as $line) {
            if ($line === '') {
                continue;
            }
            if (($line[0] === ' ' || $line[0] === "\t") && $name !== null) {
                $last = count($out[$name]) - 1;
                $out[$name][$last] .= ' '.ltrim($line);

                continue;
            }
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $colon)));
            $out[$name][] = trim(substr($line, $colon + 1));
        }

        return $out;
    }

    /** @return array{0: string, 1: string, 2: array<string, string>} */
    private static function contentType(?string $value): array
    {
        if ($value === null || trim($value) === '') {
            return ['text', 'plain', []];
        }
        [$head, $params] = self::valueAndParams($value);
        $pair = explode('/', strtolower($head), 2);
        if (count($pair) !== 2 || $pair[0] === '' || $pair[1] === '') {
            return ['text', 'plain', $params];
        }

        return [trim($pair[0]), trim($pair[1]), $params];
    }

    /** @return array{0: string, 1: array<string, string>} */
    private static function disposition(string $value): array
    {
        [$head, $params] = self::valueAndParams($value);

        return [strtolower($head) ?: 'attachment', $params];
    }

    /**
     * "type/sub; a=b; c=\"d; e\"" → ["type/sub", [a => b, c => "d; e"]], with
     * RFC 2231 pieces (filename*0*=…, filename*1*=…) joined into one
     * "filename*" (or "filename" when none was encoded).
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private static function valueAndParams(string $value): array
    {
        $parts = [];
        $current = '';
        $quoted = false;
        $len = strlen($value);
        for ($i = 0; $i < $len; $i++) {
            $c = $value[$i];
            if ($c === '\\' && $quoted && $i + 1 < $len) {
                $current .= $c.$value[++$i];

                continue;
            }
            if ($c === '"') {
                $quoted = ! $quoted;
            }
            if ($c === ';' && ! $quoted) {
                $parts[] = $current;
                $current = '';

                continue;
            }
            $current .= $c;
        }
        $parts[] = $current;
        $head = trim((string) array_shift($parts));

        $params = [];
        $pieces = [];
        foreach ($parts as $part) {
            $eq = strpos($part, '=');
            if ($eq === false) {
                continue;
            }
            $key = strtolower(trim(substr($part, 0, $eq)));
            $val = trim(substr($part, $eq + 1));
            if (strlen($val) >= 2 && $val[0] === '"' && str_ends_with($val, '"')) {
                $val = stripcslashes(substr($val, 1, -1));
            }
            if (preg_match('/^(.+)\*(\d+)(\*?)$/', $key, $m)) {
                $pieces[$m[1]][(int) $m[2]] = [$val, $m[3] === '*'];

                continue;
            }
            $params[$key] = $val;
        }
        foreach ($pieces as $name => $list) {
            ksort($list);
            $encoded = (bool) ($list[array_key_first($list)][1] ?? false);
            $joined = implode('', array_map(static fn (array $p): string => $p[0], $list));
            $params[$encoded ? $name.'*' : $name] = $joined;
        }

        return [$head, $params];
    }

    /**
     * An address header → IMAP ENVELOPE addresses [name, route, mailbox, host];
     * null when there are none. Groups ("undisclosed-recipients:;") give
     * their members only.
     *
     * @return list<array{0: ?string, 1: null, 2: string, 3: ?string}>|null
     */
    public static function addresses(?string $value): ?array
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $tokens = [];
        $current = '';
        $quoted = false;
        $angle = 0;
        $paren = 0;
        $len = strlen($value);
        for ($i = 0; $i < $len; $i++) {
            $c = $value[$i];
            if ($c === '\\' && $i + 1 < $len) {
                $current .= $c.$value[++$i];

                continue;
            }
            if ($c === '"' && $paren === 0) {
                $quoted = ! $quoted;
            } elseif (! $quoted) {
                match ($c) {
                    '<' => $angle++,
                    '>' => $angle = max(0, $angle - 1),
                    '(' => $paren++,
                    ')' => $paren = max(0, $paren - 1),
                    default => null,
                };
            }
            if (($c === ',' || $c === ';') && ! $quoted && $angle === 0 && $paren === 0) {
                $tokens[] = $current;
                $current = '';

                continue;
            }
            $current .= $c;
        }
        $tokens[] = $current;

        $out = [];
        foreach ($tokens as $token) {
            $token = trim($token);
            // A group's name: "Team: a@x.com, b@x.com;" — the members stay.
            if (preg_match('/^[^"<@(]*:\s*(.*)$/s', $token, $g)) {
                $token = trim($g[1]);
            }
            if ($token === '') {
                continue;
            }
            $name = null;
            if (preg_match('/^(.*)<([^>]*)>/s', $token, $m)) {
                $name = trim($m[1]);
                $address = trim($m[2]);
            } else {
                if (preg_match('/\(([^)]*)\)/', $token, $comment)) {
                    $name = trim($comment[1]);
                }
                $address = trim((string) preg_replace('/\([^)]*\)/', '', $token));
            }
            if ($name !== null && strlen($name) >= 2 && $name[0] === '"' && str_ends_with($name, '"')) {
                $name = stripcslashes(substr($name, 1, -1));
            }
            $address = trim($address, " \t\"'");
            if ($address === '') {
                continue;
            }
            $at = strrpos($address, '@');
            $out[] = [$name !== '' ? $name : null, null, $at === false ? $address : substr($address, 0, $at), $at === false ? null : substr($address, $at + 1)];
        }

        return $out === [] ? null : $out;
    }
}
