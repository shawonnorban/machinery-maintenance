<?php

declare(strict_types=1);

namespace App\Modules\Mail\Imap;

use RuntimeException;

/** The server answered a command with NO or BAD (Mail, AnnotechERP 40). */
final class ImapCommandFailed extends RuntimeException
{
    public function __construct(public readonly string $status, string $text)
    {
        parent::__construct($status.' '.$text);
    }
}
