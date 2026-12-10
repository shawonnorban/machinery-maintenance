<?php

declare(strict_types=1);

namespace App\Modules\Mail\Contracts;

use App\Modules\Mail\Support\MailConnectionFailed;
use App\Modules\Mail\Support\MailFolder;
use App\Modules\Mail\Support\MailFolderStatus;
use App\Modules\Mail\Support\MailServer;

/**
 * One way of talking to a mailbox's server (Mail, AnnotechERP 40, plan 40/01 §5).
 * IMAP comes first (Norban's own Dovecot server); Microsoft Graph and POP3
 * sit behind the same contract later, so the tables, jobs and screens never
 * ask which one is in use.
 *
 * Step 0 holds what a connection needs to say what the server is and what is
 * in it; fetching, flags, moving, appending and sending join in steps 2 and 4.
 */
interface MailAdapter
{
    /** @throws MailConnectionFailed when the server cannot be reached or refuses the login */
    public function connect(MailServer $server): void;

    public function disconnect(): void;

    /**
     * What the server says it can do after the login, upper case
     * (IDLE, CONDSTORE, UIDPLUS, QUOTA …).
     *
     * @return list<string>
     */
    public function capabilities(): array;

    /** @return list<MailFolder> every folder of the mailbox, the server's own order */
    public function folders(): array;

    /** Counts and UID markers of one folder, read without selecting it for writing. */
    public function status(string $path): MailFolderStatus;
}
