<?php

declare(strict_types=1);

namespace App\Modules\Mail\Send;

use App\Modules\Mail\Imap\ImapConnection;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailboxFolder;
use App\Modules\Mail\Sync\Pop3Sync;
use Throwable;

/**
 * A sent mail's copy in the mailbox's Sent folder on the server (APPEND,
 * already read), so Outlook and every other client see it too; the next
 * sync brings it into Sent Items here. A POP3 mailbox has no Sent on the
 * server: the copy goes straight into the ERP's own Sent Items. A missing copy undoes nothing: the
 * mail itself went.
 */
final class SentCopy
{
    public static function append(MailAccount $account, string $raw): bool
    {
        $account->loadMissing('host');
        if ($account->host?->isPop3()) {
            // POP3 cannot take a mail: the copy is kept in the ERP's own Sent (user, 2026-12-23).
            try {
                return app(Pop3Sync::class)->keepSent($account, $raw);
            } catch (Throwable) {
                return false;
            }
        }
        $sent = MailboxFolder::query()->where('mail_account_id', $account->id)->where('kind', 'sent')->orderBy('path')->first();
        if ($sent === null) {
            return false;
        }
        $account->loadMissing('host');
        $imap = new ImapConnection;
        try {
            $imap->open($account->host->incomingFor($account));
            $imap->command('APPEND '.$imap->quote($sent->path).' (\Seen) '.$imap->quote($raw));
            $account->forceFill(['next_sync_at' => now()])->save(); // bring it into Sent Items soon

            return true;
        } catch (Throwable) {
            return false;
        } finally {
            $imap->close();
        }
    }
}
