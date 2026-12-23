<?php

declare(strict_types=1);

namespace App\Modules\Mail\Imap;

use App\Modules\Mail\Support\MailConnectionFailed;
use App\Modules\Mail\Support\MailServer;
use RuntimeException;

/**
 * A small IMAP client of our own (Mail, AnnotechERP 40, step 2).
 *
 * webklex/php-imap's response parser breaks on quoted strings inside nested
 * lists — exactly what ENVELOPE and BODYSTRUCTURE are — so sync reads the
 * server itself: one socket, TLS from the start or after STARTTLS, the
 * approved certificate pinned by its SHA-256 fingerprint, and a proper
 * reader for atoms, quoted strings, {n} literals, lists and BODY[...] keys.
 *
 * A literal bigger than the sink threshold (an attachment) goes straight to
 * the given file instead of memory, so a 48 MB attachment on a small server
 * costs a few KB of RAM.
 */
class ImapConnection
{
    /** @var resource|null */
    private $socket = null;

    private int $tagNo = 0;

    /** @var list<string> */
    private array $capabilities = [];

    /** @var (callable(string): void)|null where the next big literal goes, chunk by chunk */
    private $sink = null;

    private int $sinkThreshold = 262144;

    /** @throws MailConnectionFailed */
    public function open(MailServer $server): void
    {
        $this->close();
        $pinned = $server->pinnedFingerprint !== null;
        $ssl = [
            'verify_peer' => ! $pinned, 'verify_peer_name' => ! $pinned, 'allow_self_signed' => $pinned,
            'peer_name' => $server->host, 'SNI_enabled' => true,
        ];
        if ($pinned) {
            $ssl['peer_fingerprint'] = ['sha256' => $server->pinnedFingerprint];
        }
        $warnings = [];
        set_error_handler(static function (int $no, string $text) use (&$warnings): bool {
            $warnings[] = $text;

            return true;
        });
        try {
            $context = stream_context_create(['ssl' => $ssl]);
            $scheme = $server->encryption === 'ssl' ? 'ssl' : 'tcp';
            $socket = stream_socket_client("{$scheme}://{$server->host}:{$server->port}", $no, $text, $server->timeoutSeconds, STREAM_CLIENT_CONNECT, $context);
            if ($socket === false) {
                throw self::failure($warnings, $text ?: 'connection failed');
            }
            stream_set_timeout($socket, $server->timeoutSeconds);
            $this->socket = $socket;
            $greeting = $this->readLine();
            if (! str_starts_with($greeting, '* OK') && ! str_starts_with($greeting, '* PREAUTH')) {
                throw new MailConnectionFailed(MailConnectionFailed::UNREACHABLE, 'Not an IMAP server: '.$greeting);
            }
            if ($server->encryption === 'starttls') {
                $this->command('STARTTLS');
                if (stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                    throw self::failure($warnings, 'TLS failed');
                }
            }
        } catch (MailConnectionFailed $e) {
            $this->close();

            throw $e;
        } catch (RuntimeException $e) {
            $this->close();

            throw self::failure($warnings, $e->getMessage());
        } finally {
            restore_error_handler();
        }

        try {
            $this->command('LOGIN '.$this->quote($server->username).' '.$this->quote($server->password));
        } catch (ImapCommandFailed $e) {
            $this->close();

            throw new MailConnectionFailed(MailConnectionFailed::LOGIN, 'The mail server refused the user name or password: '.$e->getMessage(), $e);
        }
        $this->capabilities = $this->loadCapabilities();
    }

    public function close(): void
    {
        if ($this->socket !== null) {
            @fwrite($this->socket, 'z'.(++$this->tagNo)." LOGOUT\r\n");
            @fclose($this->socket);
        }
        $this->socket = null;
    }

    public function isOpen(): bool
    {
        return $this->socket !== null && ! feof($this->socket);
    }

    /** @return list<string> */
    public function capabilities(): array
    {
        return $this->capabilities;
    }

    public function can(string $capability): bool
    {
        return in_array(strtoupper($capability), $this->capabilities, true);
    }

    /**
     * Sends one command and reads to its tagged answer.
     *
     * @return list<list<mixed>> the untagged answers, each a list of values
     *
     * @throws ImapCommandFailed on NO or BAD
     */
    public function command(string $command): array
    {
        if ($this->socket === null) {
            throw new RuntimeException('The IMAP connection is closed.');
        }
        $tag = 'a'.(++$this->tagNo);
        if (fwrite($this->socket, $tag.' '.$command."\r\n") === false) {
            throw new RuntimeException('Could not write to the mail server.');
        }
        $untagged = [];
        while (true) {
            [$first, $values, $text] = $this->readResponse();
            if ($first === '*') {
                $untagged[] = $values;

                continue;
            }
            if ($first === '+') {
                continue;
            }
            if ($first === $tag) {
                $status = strtoupper((string) ($values[0] ?? ''));
                if ($status !== 'OK') {
                    throw new ImapCommandFailed($status, $text);
                }

                return $untagged;
            }
        }
    }

    /**
     * Sends a command whose big literals (an attachment's section) are written
     * to `$sink` in chunks rather than kept; the returned value then holds
     * ['__sunk' => bytes] in their place.
     *
     * @param  callable(string): void  $sink
     * @return list<list<mixed>>
     */
    public function commandToSink(string $command, callable $sink): array
    {
        $this->sink = $sink;
        try {
            return $this->command($command);
        } finally {
            $this->sink = null;
        }
    }

    /**
     * IMAP quoted string, or — for a line break or a non-ASCII byte — a
     * non-synchronising literal (LITERAL+, RFC 7888), which Dovecot and
     * GreenMail both offer, so the command still goes in one write.
     */
    public function quote(string $value): string
    {
        if (preg_match('/[\r\n\x80-\xff]/', $value) === 1) {
            return '{'.strlen($value)."+}\r\n".$value;
        }

        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }

    /** @return list<string> */
    private function loadCapabilities(): array
    {
        foreach ($this->command('CAPABILITY') as $values) {
            if (strtoupper((string) ($values[0] ?? '')) === 'CAPABILITY') {
                return array_values(array_map(static fn ($c): string => strtoupper((string) $c), array_slice($values, 1)));
            }
        }

        return [];
    }

    // ---- reading ---------------------------------------------------------

    private string $buffer = '';

    private int $pos = 0;

    /**
     * One whole response: its first token (*, + or the tag) and its values.
     * Status answers (OK / NO / BAD / BYE / PREAUTH) keep their text raw.
     *
     * @return array{0: string, 1: list<mixed>, 2: string}
     */
    private function readResponse(): array
    {
        $this->buffer = $this->readLine();
        $this->pos = 0;
        $first = $this->atom();
        if ($first === '+') {
            return ['+', [], substr($this->buffer, $this->pos)];
        }
        $this->spaces();
        $second = $this->atom();
        $upper = strtoupper($second);
        if (in_array($upper, ['OK', 'NO', 'BAD', 'BYE', 'PREAUTH'], true)) {
            return [$first, [$upper], trim(substr($this->buffer, $this->pos))];
        }
        $values = [$second];
        while (true) {
            $this->spaces();
            if ($this->pos >= strlen($this->buffer)) {
                break;
            }
            $values[] = $this->value();
        }

        return [$first, $values, ''];
    }

    private function value(): mixed
    {
        $c = $this->buffer[$this->pos] ?? '';
        if ($c === '(') {
            $this->pos++;
            $list = [];
            while (true) {
                $this->spaces();
                if ($this->pos >= strlen($this->buffer)) {
                    // A list may run across a literal onto the next line.
                    $this->buffer .= $this->readLine();

                    continue;
                }
                if ($this->buffer[$this->pos] === ')') {
                    $this->pos++;

                    return $list;
                }
                $list[] = $this->value();
            }
        }
        if ($c === '"') {
            return $this->quoted();
        }
        if ($c === '{') {
            return $this->literal();
        }
        $atom = $this->atom();

        return strtoupper($atom) === 'NIL' ? null : $atom;
    }

    private function quoted(): string
    {
        $this->pos++;
        $out = '';
        $len = strlen($this->buffer);
        while ($this->pos < $len) {
            $c = $this->buffer[$this->pos++];
            if ($c === '\\') {
                $out .= $this->buffer[$this->pos++] ?? '';

                continue;
            }
            if ($c === '"') {
                return $out;
            }
            $out .= $c;
        }
        throw new RuntimeException('Unterminated quoted string from the mail server.');
    }

    /** {n}CRLF then n bytes; the rest of the response line follows them. */
    private function literal(): mixed
    {
        $close = strpos($this->buffer, '}', $this->pos);
        if ($close === false) {
            throw new RuntimeException('Broken literal from the mail server.');
        }
        $size = (int) substr($this->buffer, $this->pos + 1, $close - $this->pos - 1);
        $this->pos = strlen($this->buffer); // the literal starts on the next bytes
        $value = $this->sink !== null && $size > $this->sinkThreshold ? $this->readSunk($size) : $this->readBytes($size);
        $this->buffer .= $this->readLine();

        return $value;
    }

    /** An atom; a BODY[...] key keeps its brackets (with spaces and parentheses inside) and its <partial>. */
    private function atom(): string
    {
        $len = strlen($this->buffer);
        $start = $this->pos;
        while ($this->pos < $len) {
            $c = $this->buffer[$this->pos];
            if ($c === '[') {
                $end = strpos($this->buffer, ']', $this->pos);
                $this->pos = $end === false ? $len : $end + 1;

                continue;
            }
            if ($c === ' ' || $c === '(' || $c === ')' || $c === '"' || $c === '{' || $c === "\r" || $c === "\n") {
                break;
            }
            $this->pos++;
        }

        return substr($this->buffer, $start, $this->pos - $start);
    }

    private function spaces(): void
    {
        $len = strlen($this->buffer);
        while ($this->pos < $len && ($this->buffer[$this->pos] === ' ')) {
            $this->pos++;
        }
    }

    /** One line without its CRLF. */
    private function readLine(): string
    {
        $line = fgets($this->socket);
        if ($line === false) {
            $meta = stream_get_meta_data($this->socket);
            throw new RuntimeException($meta['timed_out'] ? 'The mail server did not answer in time.' : 'The mail server closed the connection.');
        }

        return rtrim($line, "\r\n");
    }

    private function readBytes(int $size): string
    {
        $out = '';
        while (strlen($out) < $size) {
            $chunk = fread($this->socket, min(65536, $size - strlen($out)));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('The mail server stopped in the middle of a message.');
            }
            $out .= $chunk;
        }

        return $out;
    }

    /** @return array{__sunk: int} */
    private function readSunk(int $size): array
    {
        $left = $size;
        while ($left > 0) {
            $chunk = fread($this->socket, min(65536, $left));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('The mail server stopped in the middle of an attachment.');
            }
            ($this->sink)($chunk);
            $left -= strlen($chunk);
        }

        return ['__sunk' => $size];
    }

    /** @param list<string> $warnings */
    protected static function failure(array $warnings, string $message): MailConnectionFailed
    {
        $text = strtolower(implode(' | ', [...$warnings, $message]));
        $reason = str_contains($text, 'peer_fingerprint') || str_contains($text, 'certificate') || str_contains($text, 'ssl routines')
            ? MailConnectionFailed::CERTIFICATE : MailConnectionFailed::UNREACHABLE;

        return new MailConnectionFailed($reason, ($reason === MailConnectionFailed::CERTIFICATE
            ? 'The server\'s certificate is not trusted and is not the approved one: ' : 'Could not reach the mail server: ').implode(' | ', [...$warnings, $message]));
    }
}
