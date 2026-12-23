<?php

declare(strict_types=1);

namespace App\Modules\Mail\Support;

use InvalidArgumentException;

/**
 * Where and how to reach one mailbox's incoming server (Mail, AnnotechERP 40).
 *
 * `ssl` opens TLS at once (993 / 995), `starttls` upgrades a plain
 * connection (143 / 110 with STLS). `none` stays plain — the user, on
 * 2026-12-23, wanted the server set exactly as Outlook has it (POP3 110 and
 * SMTP 25 without security), so the screen warns that the password then goes
 * in clear, and the choice is the admin's.
 *
 * A server whose certificate does not check out (Norban's is Dovecot's
 * self-signed default, expired in 2018) is trusted only by its pinned SHA-256
 * fingerprint, which an admin approves once on Test connection (step 1).
 */
final class MailServer
{
    public const PROTOCOLS = ['imap', 'pop3'];

    public const ENCRYPTIONS = ['ssl', 'starttls', 'none'];

    public function __construct(
        public readonly string $protocol,
        public readonly string $host,
        public readonly int $port,
        public readonly string $encryption,
        public readonly string $username,
        #[\SensitiveParameter] public readonly string $password,
        public readonly ?string $pinnedFingerprint = null,
        public readonly int $timeoutSeconds = 30,
    ) {
        if (! in_array($protocol, self::PROTOCOLS, true)) {
            throw new InvalidArgumentException("Unsupported mail protocol [{$protocol}].");
        }
        if (! in_array($encryption, self::ENCRYPTIONS, true)) {
            throw new InvalidArgumentException("Mail encryption must be one of ssl, starttls, none; [{$encryption}] given.");
        }
        if ($host === '' || $port < 1 || $port > 65535) {
            throw new InvalidArgumentException('A mail server needs a host and a port between 1 and 65535.');
        }
        if ($pinnedFingerprint !== null && ! preg_match('/^[0-9a-f]{64}$/', $pinnedFingerprint)) {
            throw new InvalidArgumentException('A pinned certificate fingerprint is 64 lower-case hex characters (SHA-256).');
        }
    }

    /** The password never shows in a dump or a log line. */
    public function __debugInfo(): array
    {
        return ['protocol' => $this->protocol, 'host' => $this->host, 'port' => $this->port, 'encryption' => $this->encryption,
            'username' => $this->username, 'password' => '***', 'pinnedFingerprint' => $this->pinnedFingerprint, 'timeoutSeconds' => $this->timeoutSeconds];
    }
}
