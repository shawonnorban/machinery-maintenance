<?php

declare(strict_types=1);

namespace App\Modules\Mail\Support;

/**
 * Looks at a mail server without logging in (Mail, AnnotechERP 40, step 1):
 * opens TLS the way the mailbox will (at once on `ssl`, after STARTTLS on
 * `starttls`), reads the certificate it shows, and on SMTP reads what EHLO
 * offers after TLS (SIZE, AUTH). "Test connection" shows this to the admin,
 * who approves the certificate by its fingerprint when it is not one the
 * system already trusts (Norban: Dovecot's self-signed default, expired 2018).
 *
 * A second handshake with normal verification says whether the certificate
 * is trusted as it is; only then is no pin needed.
 */
class ServerProbe
{
    private const HELLO = 'annotech-erp.local';

    /** @return array{certificate: ?array<string, mixed>, greeting: ?string, error: ?string} */
    public function imap(string $host, int $port, string $encryption, int $timeout = 10): array
    {
        return $this->run($host, $port, $encryption, $timeout, 'imap');
    }

    /** @return array{certificate: ?array<string, mixed>, greeting: ?string, error: ?string, capabilities: list<string>, size: ?int, auth: list<string>} */
    public function smtp(string $host, int $port, string $encryption, int $timeout = 10): array
    {
        return $this->run($host, $port, $encryption, $timeout, 'smtp');
    }

    /** @return array<string, mixed> */
    private function run(string $host, int $port, string $encryption, int $timeout, string $protocol): array
    {
        $out = ['certificate' => null, 'greeting' => null, 'error' => null];
        if ($protocol === 'smtp') {
            $out += ['capabilities' => [], 'size' => null, 'auth' => []];
        }

        $warnings = [];
        set_error_handler(static function (int $no, string $text) use (&$warnings): bool {
            $warnings[] = $text;

            return true;
        });
        try {
            $socket = $this->open($host, $port, $encryption, $timeout, $protocol, false, $out);
            if ($socket === null) {
                $out['error'] = $out['error'] ?? ('Could not reach '.$host.':'.$port.($warnings ? ' — '.end($warnings) : ''));

                return $out;
            }
            $params = stream_context_get_params($socket);
            $cert = $params['options']['ssl']['peer_certificate'] ?? null;
            if ($protocol === 'smtp') {
                $lines = $this->command($socket, 'EHLO '.self::HELLO, '250');
                $out = array_merge($out, $this->ehlo($lines));
                $this->say($socket, 'QUIT');
            } else {
                $this->say($socket, 'z9 LOGOUT');
            }
            fclose($socket);
            if ($cert === null) {
                $out['error'] = 'The server did not show a certificate.';

                return $out;
            }
            $trustedSocket = $this->open($host, $port, $encryption, $timeout, $protocol, true, $ignored);
            $trusted = $trustedSocket !== null;
            if ($trustedSocket !== null) {
                fclose($trustedSocket);
            }
            $out['certificate'] = self::describe($cert, $trusted);
        } finally {
            restore_error_handler();
        }

        return $out;
    }

    /**
     * A TLS stream to the server, or null. `verify` checks the chain and the
     * host name; otherwise the certificate is only captured.
     *
     * @param  array<string, mixed>|null  $out
     * @return resource|null
     */
    private function open(string $host, int $port, string $encryption, int $timeout, string $protocol, bool $verify, ?array &$out)
    {
        $ssl = ['capture_peer_cert' => true, 'verify_peer' => $verify, 'verify_peer_name' => $verify, 'allow_self_signed' => ! $verify, 'peer_name' => $host, 'SNI_enabled' => true];
        $context = stream_context_create(['ssl' => $ssl]);
        $scheme = $encryption === 'ssl' ? 'ssl' : 'tcp';
        $socket = stream_socket_client("{$scheme}://{$host}:{$port}", $no, $text, $timeout, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            return null;
        }
        stream_set_timeout($socket, $timeout);

        if ($encryption === 'ssl') {
            $greeting = $this->reply($socket);
            if ($out !== null) {
                $out['greeting'] = $greeting[0] ?? null;
            }

            return $socket;
        }

        // STARTTLS: greeting, the upgrade, then TLS on the same socket.
        $greeting = $this->reply($socket);
        if ($out !== null) {
            $out['greeting'] = $greeting[0] ?? null;
        }
        if ($protocol === 'smtp') {
            $this->command($socket, 'EHLO '.self::HELLO, '250');
            $ok = $this->command($socket, 'STARTTLS', '220') !== null;
        } else {
            $ok = $this->command($socket, 'a1 STARTTLS', 'a1 OK') !== null;
        }
        if (! $ok) {
            if ($out !== null) {
                $out['error'] = 'The server does not offer STARTTLS on this port.';
            }
            fclose($socket);

            return null;
        }
        if (stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
            fclose($socket);

            return null;
        }

        return $socket;
    }

    /**
     * Sends a line and reads the answer; null when it does not start as expected.
     *
     * @param  resource  $socket
     * @return list<string>|null
     */
    private function command($socket, string $line, string $expect): ?array
    {
        $this->say($socket, $line);
        $lines = $this->reply($socket, str_contains($expect, ' ') ? strtok($expect, ' ') : null);

        return $lines !== [] && str_starts_with(end($lines), $expect) ? $lines : null;
    }

    /** @param resource $socket */
    private function say($socket, string $line): void
    {
        @fwrite($socket, $line."\r\n");
    }

    /**
     * Lines up to the end of one answer: SMTP "250 x" (not "250-x"), IMAP the
     * tagged line (or the first line for a greeting).
     *
     * @param  resource  $socket
     * @return list<string>
     */
    private function reply($socket, ?string $tag = null): array
    {
        $lines = [];
        for ($i = 0; $i < 60 && ($line = fgets($socket)) !== false; $i++) {
            $line = rtrim($line, "\r\n");
            $lines[] = $line;
            if ($tag !== null ? str_starts_with($line, $tag.' ') : (preg_match('/^\d{3} /', $line) === 1 || str_starts_with($line, '* '))) {
                break;
            }
        }

        return $lines;
    }

    /**
     * @param  list<string>|null  $lines
     * @return array{capabilities: list<string>, size: ?int, auth: list<string>}
     */
    private function ehlo(?array $lines): array
    {
        $caps = [];
        $size = null;
        $auth = [];
        foreach (array_slice($lines ?? [], 1) as $line) {
            $cap = strtoupper(trim(substr($line, 4)));
            if ($cap === '') {
                continue;
            }
            $caps[] = $cap;
            if (preg_match('/^SIZE\s+(\d+)/', $cap, $m)) {
                $size = (int) $m[1];
            }
            if (str_starts_with($cap, 'AUTH ')) {
                $auth = array_values(array_filter(explode(' ', substr($cap, 5))));
            }
        }

        return ['capabilities' => $caps, 'size' => $size, 'auth' => $auth];
    }

    /**
     * What the admin sees before approving a certificate.
     *
     * @param  \OpenSSLCertificate|resource|string  $cert
     * @return array<string, mixed>
     */
    public static function describe($cert, bool $trusted): array
    {
        $info = openssl_x509_parse($cert) ?: [];
        $name = static fn (array $part): string => (string) ($part['CN'] ?? $part['O'] ?? implode(', ', array_map('strval', array_filter($part, 'is_string'))));
        $validTo = isset($info['validTo_time_t']) ? (int) $info['validTo_time_t'] : null;
        $subject = $name($info['subject'] ?? []);
        $issuer = $name($info['issuer'] ?? []);

        return [
            'fingerprint' => (string) openssl_x509_fingerprint($cert, 'sha256'),
            'subject' => $subject,
            'issuer' => $issuer,
            'names' => isset($info['extensions']['subjectAltName']) ? (string) $info['extensions']['subjectAltName'] : null,
            'valid_from' => isset($info['validFrom_time_t']) ? date(DATE_ATOM, (int) $info['validFrom_time_t']) : null,
            'valid_to' => $validTo !== null ? date(DATE_ATOM, $validTo) : null,
            'expired' => $validTo !== null && $validTo < time(),
            'self_signed' => ($info['subject'] ?? null) === ($info['issuer'] ?? null),
            'trusted' => $trusted,
        ];
    }
}
