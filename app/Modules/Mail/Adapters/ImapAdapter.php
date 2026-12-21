<?php

declare(strict_types=1);

namespace App\Modules\Mail\Adapters;

use App\Modules\Mail\Contracts\MailAdapter;
use App\Modules\Mail\Imap\ImapCommandFailed;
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
    /** The folders Mail needs on the server, and the names it gives them when it makes them. */
    public const NEEDED = ['sent', 'trash', 'junk', 'archive'];

    private const NAMES = ['sent' => 'Sent', 'trash' => 'Trash', 'junk' => 'Junk', 'archive' => 'Archive'];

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

    /**
     * Makes the folders Mail needs that the account does not have yet —
     * Sent (the copy of what is sent), Trash (Delete), Junk and Archive — in
     * the server's own place for personal folders (its NAMESPACE prefix and
     * separator: "Sent" on Norban's Dovecot, "INBOX.Sent" on a Courier-style
     * server), marked for their use where the server allows it
     * (CREATE-SPECIAL-USE), and subscribed so Outlook over IMAP shows them
     * too. A mailbox that was only ever read over POP3 has none of them.
     *
     * @param  list<MailFolder>  $have
     * @return list<string> the kinds made
     */
    public function ensureFolders(array $have, array $kinds = self::NEEDED): array
    {
        $imap = $this->connection();
        $present = array_map(fn (MailFolder $f): string => $f->kind, $have);
        $paths = array_map(fn (MailFolder $f): string => strtolower($f->path), $have);
        [$prefix, $delimiter] = $this->personalNamespace($have);
        $made = [];
        foreach ($kinds as $kind) {
            if (in_array($kind, $present, true)) {
                continue;
            }
            $path = $prefix.self::NAMES[$kind];
            if (in_array(strtolower($path), $paths, true)) {
                continue; // there under that name already, only not recognised: leave it be
            }
            $use = $imap->can('CREATE-SPECIAL-USE') ? ' (USE (\\'.ucfirst($kind).'))' : '';
            try {
                $imap->command('CREATE '.$imap->quote($path).$use);
            } catch (ImapCommandFailed) {
                if ($use === '') {
                    continue;
                }
                try {
                    $imap->command('CREATE '.$imap->quote($path)); // the marking refused, the folder still wanted
                } catch (ImapCommandFailed) {
                    continue;
                }
            }
            try {
                $imap->command('SUBSCRIBE '.$imap->quote($path));
            } catch (ImapCommandFailed) {
                // Unsubscribed it still works here; only some clients would not list it.
            }
            $made[] = $kind;
        }

        return $made;
    }

    /**
     * Where personal folders go: the NAMESPACE answer's first personal
     * prefix, else beside INBOX ("" — or "INBOX." when the server keeps
     * everything under INBOX).
     *
     * @param  list<MailFolder>  $have
     * @return array{0: string, 1: string}
     */
    private function personalNamespace(array $have): array
    {
        $imap = $this->connection();
        if ($imap->can('NAMESPACE')) {
            try {
                foreach ($imap->command('NAMESPACE') as $values) {
                    $personal = strtoupper((string) ($values[0] ?? '')) === 'NAMESPACE' ? ($values[1][0] ?? null) : null;
                    if (is_array($personal)) {
                        return [(string) ($personal[0] ?? ''), (string) ($personal[1] ?? '/')];
                    }
                }
            } catch (ImapCommandFailed) {
                // Fall back to what LIST showed.
            }
        }
        $inbox = collect($have)->first(fn (MailFolder $f): bool => $f->kind === 'inbox');
        $nested = collect($have)->contains(fn (MailFolder $f): bool => $f->delimiter !== null && str_starts_with(strtoupper($f->path), 'INBOX'.$f->delimiter));

        return [$nested ? 'INBOX'.$inbox?->delimiter : '', (string) ($inbox?->delimiter ?? '/')];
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
