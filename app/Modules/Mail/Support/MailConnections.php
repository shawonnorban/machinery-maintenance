<?php

declare(strict_types=1);

namespace App\Modules\Mail\Support;

use App\Modules\Mail\Imap\ImapConnection;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Pop3\Pop3Mailbox;

/**
 * The connection to read one mailbox's mail with (Mail, AnnotechERP 40):
 * IMAP, or POP3 answering the same reads (user, 2026-12-23). Not opened yet;
 * the caller opens it with `$account->host->incomingFor($account)` and
 * closes it.
 */
final class MailConnections
{
    public static function for(MailAccount $account): ImapConnection
    {
        $account->loadMissing('host');

        return $account->host?->isPop3() ? new Pop3Mailbox((string) $account->id) : new ImapConnection;
    }
}
