<?php

declare(strict_types=1);

namespace App\Modules\Mail\Pop3;

use App\Modules\Mail\Imap\ImapCommandFailed;
use App\Modules\Mail\Imap\ImapConnection;
use App\Modules\Mail\Support\MailConnectionFailed;
use App\Modules\Mail\Support\MailServer;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A POP3 mailbox (Mail, AnnotechERP 40; user, 2026-12-23: "Incoming POP3
 * port 110 … সে অনুযায়ী করতে হবে"), answering the few IMAP commands the
 * rest of Mail sends to read a mail — so opening a mail, its attachments,
 * a forward's files and AI Import work the same whichever the server is:
 *
 *  - EXAMINE / SELECT: nothing to do; POP3 has only the Inbox, and a mail
 *    moved to another folder here is still the same mail on the server.
 *  - UID FETCH <uids> (… ENVELOPE BODYSTRUCTURE BODY.PEEK[section]<0.n> …):
 *    the mail is found by its UIDL (mail_pop_uidls: the uid here is that
 *    row's id), taken whole with RETR and read by RawMessage.
 *
 * Anything else (STORE, MOVE, APPEND) is IMAP's own and refused: with POP3
 * folders, read marks and deletes stay on the ERP side, and the server's
 * copy is never removed — Outlook's "Leave a copy on the server".
 *
 * The plain connection, STLS (110) and TLS at once (995) follow the server
 * settings, with the approved certificate pinned as for IMAP. The last mail
 * read is kept, so its text, pictures and files take one RETR.
 */
class Pop3Mailbox extends ImapConnection
{
    /** @var resource|null */
    private $pop = null;

    private bool $offline = false;

    /** @var array<int, string>|null message number → UIDL */
    private ?array $uidls = null;

    /** @var array<int, RawMessage> uid → the mail, the last one read (and any given up front) */
    private array $cache = [];

    /** @var array<int, true> uids given up front, never dropped from the cache */
    private array $pinned = [];

    /** @var list<string> */
    private array $capa = [];

    /** @var (callable(string): void)|null */
    private $popSink = null;

    public function __construct(private readonly ?string $accountId = null) {}

    /** Mails already in hand (a sent mail's copy), answered without a server. */
    public static function offline(array $raws): self
    {
        $self = new self;
        $self->offline = true;
        foreach ($raws as $uid => $raw) {
            $self->remember((int) $uid, $raw instanceof RawMessage ? $raw : new RawMessage((string) $raw), true);
        }

        return $self;
    }

    /** @throws MailConnectionFailed */
    public function open(MailServer $server): void
    {
        $this->close();
        $pinned = $server->pinnedFingerprint !== null;
        $ssl = ['verify_peer' => ! $pinned, 'verify_peer_name' => ! $pinned, 'allow_self_signed' => $pinned, 'peer_name' => $server->host, 'SNI_enabled' => true];
        if ($pinned) {
            $ssl['peer_fingerprint'] = ['sha256' => $server->pinnedFingerprint];
        }
        $warnings = [];
        set_error_handler(static function (int $no, string $text) use (&$warnings): bool {
            $warnings[] = $text;

            return true;
        });
        try {
            $scheme = $server->encryption === 'ssl' ? 'ssl' : 'tcp';
            $socket = stream_socket_client("{$scheme}://{$server->host}:{$server->port}", $no, $text, $server->timeoutSeconds, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => $ssl]));
            if ($socket === false) {
                throw self::failure($warnings, $text ?: 'connection failed');
            }
            stream_set_timeout($socket, $server->timeoutSeconds);
            $this->pop = $socket;
            $greeting = $this->line();
            if (! str_starts_with($greeting, '+OK')) {
                throw new MailConnectionFailed(MailConnectionFailed::UNREACHABLE, 'Not a POP3 server: '.$greeting);
            }
            if ($server->encryption === 'starttls') {
                $this->say('STLS');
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
            $this->say('USER '.$server->username);
            $this->say('PASS '.$server->password);
        } catch (ImapCommandFailed $e) {
            $this->close();

            throw new MailConnectionFailed(MailConnectionFailed::LOGIN, 'The mail server refused the user name or password: '.$e->getMessage(), $e);
        }
        try {
            $this->capa = array_values(array_filter(array_map(static fn (string $l): string => strtoupper(trim(strtok($l, ' ') ?: '')), explode("\n", $this->multi('CAPA')))));
        } catch (ImapCommandFailed) {
            $this->capa = [];
        }
    }

    public function close(): void
    {
        if ($this->pop !== null) {
            @fwrite($this->pop, "QUIT\r\n");
            @fclose($this->pop);
        }
        $this->pop = null;
        $this->uidls = null;
    }

    public function isOpen(): bool
    {
        return $this->offline || ($this->pop !== null && ! feof($this->pop));
    }

    /** @return list<string> */
    public function capabilities(): array
    {
        return ['POP3', ...$this->capa];
    }

    /** No IMAP extension is there to use. */
    public function can(string $capability): bool
    {
        return false;
    }

    /** @return array{0: int, 1: int} mails in the Inbox and their bytes */
    public function stat(): array
    {
        $parts = explode(' ', $this->say('STAT'));

        return [(int) ($parts[0] ?? 0), (int) ($parts[1] ?? 0)];
    }

    /** One mail's UIDL by its number now, or null. */
    public function uidlOf(int $number): ?string
    {
        try {
            $parts = explode(' ', $this->say('UIDL '.$number));
        } catch (ImapCommandFailed) {
            return null;
        }

        return isset($parts[1]) ? trim($parts[1]) : null;
    }

    /** @return array<int, string> message number → UIDL, the server's order (oldest first) */
    public function uidls(): array
    {
        if ($this->uidls === null) {
            $map = [];
            foreach (explode("\n", $this->multi('UIDL')) as $line) {
                $parts = preg_split('/\s+/', trim($line)) ?: [];
                if (count($parts) >= 2 && ctype_digit($parts[0])) {
                    $map[(int) $parts[0]] = $parts[1];
                }
            }
            $this->uidls = $map;
        }

        return $this->uidls;
    }

    /** One mail, whole, by its number now. */
    public function retrieve(int $number): RawMessage
    {
        return new RawMessage($this->multi('RETR '.$number));
    }

    /** Keeps a mail read by number under its uid here, so the FETCHes that store it do not read it again. */
    public function remember(int $uid, RawMessage $message, bool $pin = false): void
    {
        foreach (array_keys($this->cache) as $kept) {
            if (! isset($this->pinned[$kept])) {
                unset($this->cache[$kept]);
            }
        }
        $this->cache[$uid] = $message;
        if ($pin) {
            $this->pinned[$uid] = true;
        }
    }

    /** @throws ImapCommandFailed when the mail is not on the server any more */
    public function message(int $uid): RawMessage
    {
        if (isset($this->cache[$uid])) {
            return $this->cache[$uid];
        }
        if ($this->offline || $this->accountId === null) {
            throw new ImapCommandFailed('NO', 'No such mail.');
        }
        $uidl = DB::table('mail_pop_uidls')->where('id', $uid)->where('mail_account_id', $this->accountId)->value('uidl');
        $number = $uidl === null ? false : array_search($uidl, $this->uidls(), true);
        if ($number === false) {
            throw new ImapCommandFailed('NO', 'The mail is no longer on the mail server.');
        }
        $message = $this->retrieve((int) $number);
        $this->remember($uid, $message);

        return $message;
    }

    public function command(string $command): array
    {
        if (preg_match('/^(EXAMINE|SELECT|NOOP|CHECK|CLOSE)\b/i', $command)) {
            return [];
        }
        if (! preg_match('/^UID FETCH ([0-9,:]+) \((.*)\)$/is', $command, $m)) {
            throw new ImapCommandFailed('BAD', 'Not available over POP3: '.strtok($command, ' '));
        }
        preg_match_all('/BODY(?:\.PEEK)?\[[^\]]*\](?:<\d+\.\d+>)?|[A-Z0-9.]+/i', $m[2], $items);
        $out = [];
        foreach (self::uidSet($m[1]) as $seq => $uid) {
            try {
                $message = $this->message($uid);
            } catch (ImapCommandFailed) {
                continue; // as IMAP: a mail that is not there gives no answer
            }
            $out[] = [(string) ($seq + 1), 'FETCH', $this->fetch($uid, $message, $items[0])];
        }

        return $out;
    }

    public function commandToSink(string $command, callable $sink): array
    {
        $this->popSink = $sink;
        try {
            return $this->command($command);
        } finally {
            $this->popSink = null;
        }
    }

    /**
     * @param  list<string>  $items
     * @return list<mixed> KEY value KEY value …
     */
    private function fetch(int $uid, RawMessage $message, array $items): array
    {
        $list = ['UID', (string) $uid];
        foreach ($items as $item) {
            $upper = strtoupper($item);
            if (preg_match('/^BODY(?:\.PEEK)?\[(.*)\](?:<(\d+)\.(\d+)>)?$/s', $item, $b)) {
                $section = strtoupper(trim($b[1]));
                if (str_starts_with($section, 'HEADER.FIELDS')) {
                    preg_match('/\(([^)]*)\)/', $section, $names);
                    array_push($list, 'BODY['.$section.']', $message->headerFields(preg_split('/\s+/', trim($names[1] ?? '')) ?: []));

                    continue;
                }
                $bytes = $section === '' ? $message->raw() : $message->section($section);
                if ($bytes === null) {
                    continue;
                }
                $key = 'BODY['.$section.']';
                if (isset($b[2]) && $b[2] !== '') {
                    $bytes = substr($bytes, (int) $b[2], (int) $b[3]);
                    $key .= '<'.$b[2].'>';
                }
                array_push($list, $key, $this->popSink !== null ? $this->sunk($bytes) : $bytes);

                continue;
            }
            match ($upper) {
                'FLAGS' => array_push($list, 'FLAGS', []),
                'INTERNALDATE' => array_push($list, 'INTERNALDATE', $message->received()?->toRfc2822String()),
                'RFC822.SIZE' => array_push($list, 'RFC822.SIZE', (string) $message->size()),
                'ENVELOPE' => array_push($list, 'ENVELOPE', $message->envelope()),
                'BODYSTRUCTURE', 'BODY' => array_push($list, 'BODYSTRUCTURE', $message->structure()),
                default => null,
            };
        }

        return $list;
    }

    /** @return array{__sunk: int} */
    private function sunk(string $bytes): array
    {
        foreach (str_split($bytes, 65536) as $chunk) {
            ($this->popSink)($chunk);
        }

        return ['__sunk' => strlen($bytes)];
    }

    /** @return list<int> */
    private static function uidSet(string $set): array
    {
        $out = [];
        foreach (explode(',', $set) as $piece) {
            if (str_contains($piece, ':')) {
                [$a, $b] = array_map('intval', explode(':', $piece, 2));
                if ($b >= $a && $b - $a < 10000) {
                    array_push($out, ...range($a, $b));
                }

                continue;
            }
            if (ctype_digit($piece)) {
                $out[] = (int) $piece;
            }
        }

        return $out;
    }

    // ---- the POP3 conversation ------------------------------------------

    /** One command with a one-line answer: its text after "+OK". */
    private function say(string $command): string
    {
        $this->write($command);
        $line = $this->line();
        if (! str_starts_with($line, '+OK')) {
            throw new ImapCommandFailed('NO', trim((string) preg_replace('/^-ERR\s*/', '', $line)));
        }

        return trim(substr($line, 3));
    }

    /** One command with a many-line answer, up to the lone "."; dot-stuffed lines put right. */
    private function multi(string $command): string
    {
        $this->say($command);
        $lines = [];
        while (true) {
            $line = fgets($this->pop);
            if ($line === false) {
                $meta = stream_get_meta_data($this->pop);
                throw new RuntimeException($meta['timed_out'] ? 'The mail server did not answer in time.' : 'The mail server closed the connection.');
            }
            if ($line === ".\r\n" || $line === ".\n" || $line === '.') {
                break;
            }
            $lines[] = str_starts_with($line, '..') ? substr($line, 1) : $line;
        }

        return implode('', $lines);
    }

    private function write(string $command): void
    {
        if ($this->pop === null) {
            throw new RuntimeException('The POP3 connection is closed.');
        }
        if (fwrite($this->pop, $command."\r\n") === false) {
            throw new RuntimeException('Could not write to the mail server.');
        }
    }

    private function line(): string
    {
        $line = fgets($this->pop);
        if ($line === false) {
            $meta = stream_get_meta_data($this->pop);
            throw new RuntimeException($meta['timed_out'] ? 'The mail server did not answer in time.' : 'The mail server closed the connection.');
        }

        return rtrim($line, "\r\n");
    }
}
