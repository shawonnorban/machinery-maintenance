<?php

declare(strict_types=1);

namespace App\Modules\Mail\Adapters;

use App\Modules\Mail\Contracts\MailAdapter;
use App\Modules\Mail\Imap\ImapConnection;
use App\Modules\Mail\Support\MailFolder;
use App\Modules\Mail\Support\MailFolderStatus;
use App\Modules\Mail\Support\MailServer;
use LogicException;

/**
 * IMAP (Mail, AnnotechERP 40). Talks through our own ImapConnection (step 2:
 * webklex/php-imap's parser broke on ENVELOPE and BODYSTRUCTURE, so it was
 * dropped). TLS rules are the connection's: a properly signed certificate is
 * checked as usual; any other is accepted only by its pinned SHA-256
 * fingerprint, and a changed one fails as CERTIFICATE.
 */
final class ImapAdapter implements MailAdapter
{
    private ?ImapConnection $imap = null;

    public function connect(MailServer $server): void
    {
        $this->disconnect();
        $imap = new ImapConnection;
        $imap->open($server);
        $this->imap = $imap;
    }

    public function disconnect(): void
    {
        $this->imap?->close();
        $this->imap = null;
    }

    public function capabilities(): array
    {
        return $this->connection()->capabilities();
    }

    public function folders(): array
    {
        $out = [];
        foreach ($this->connection()->command('LIST "" "*"') as $values) {
            if (strtoupper((string) ($values[0] ?? '')) !== 'LIST') {
                continue;
            }
            [, $flags, $delimiter, $path] = $values + [null, [], null, ''];
            $path = (string) $path;
            $delimiter = is_string($delimiter) && $delimiter !== '' ? $delimiter : null;
            $decoded = self::decodePath($path);
            $name = $delimiter !== null && str_contains($decoded, $delimiter) ? substr($decoded, strrpos($decoded, $delimiter) + strlen($delimiter)) : $decoded;
            $out[] = MailFolder::make($path, $name, $delimiter, array_map('strval', (array) $flags));
        }

        return $out;
    }

    public function status(string $path): MailFolderStatus
    {
        $items = $this->connection()->can('CONDSTORE') ? '(MESSAGES UNSEEN UIDNEXT UIDVALIDITY HIGHESTMODSEQ)' : '(MESSAGES UNSEEN UIDNEXT UIDVALIDITY)';
        foreach ($this->connection()->command('STATUS '.$this->connection()->quote($path).' '.$items) as $values) {
            if (strtoupper((string) ($values[0] ?? '')) === 'STATUS' && is_array($values[2] ?? null)) {
                $pairs = [];
                for ($i = 0; $i + 1 < count($values[2]); $i += 2) {
                    $pairs[strtolower((string) $values[2][$i])] = $values[2][$i + 1];
                }

                return MailFolderStatus::fromServer($pairs);
            }
        }

        return new MailFolderStatus(0, null, null, null);
    }

    /** The open connection itself, for sync (UID SEARCH / FETCH / STORE), which is IMAP's own. */
    public function connection(): ImapConnection
    {
        if ($this->imap === null) {
            throw new LogicException('Connect to the mail server first.');
        }

        return $this->imap;
    }

    /** IMAP folder names are modified UTF-7 (RFC 3501 §5.1.3). */
    private static function decodePath(string $path): string
    {
        if (! str_contains($path, '&')) {
            return $path;
        }
        $decoded = @mb_convert_encoding($path, 'UTF-8', 'UTF7-IMAP');

        return is_string($decoded) && $decoded !== '' ? $decoded : $path;
    }
}
