<?php

declare(strict_types=1);

namespace App\Modules\Mail\Adapters;

use App\Modules\Mail\Contracts\MailAdapter;
use App\Modules\Mail\Pop3\Pop3Mailbox;
use App\Modules\Mail\Support\MailFolder;
use App\Modules\Mail\Support\MailFolderStatus;
use App\Modules\Mail\Support\MailServer;
use LogicException;

/**
 * POP3 (Mail, AnnotechERP 40; user, 2026-12-23), for Test login: the server
 * has only the Inbox, and STAT says how many mails are in it.
 */
final class Pop3Adapter implements MailAdapter
{
    private ?Pop3Mailbox $pop = null;

    public function connect(MailServer $server): void
    {
        $this->disconnect();
        $pop = new Pop3Mailbox;
        $pop->open($server);
        $this->pop = $pop;
    }

    public function disconnect(): void
    {
        $this->pop?->close();
        $this->pop = null;
    }

    public function capabilities(): array
    {
        return $this->connection()->capabilities();
    }

    public function folders(): array
    {
        return [MailFolder::make('INBOX', 'INBOX', null, [])];
    }

    public function status(string $path): MailFolderStatus
    {
        return new MailFolderStatus($this->connection()->stat()[0], null, null, null);
    }

    private function connection(): Pop3Mailbox
    {
        if ($this->pop === null) {
            throw new LogicException('Connect to the mail server first.');
        }

        return $this->pop;
    }
}
