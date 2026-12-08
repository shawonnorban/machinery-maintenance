<?php

declare(strict_types=1);

namespace App\Modules\Mail\Support;

use App\Modules\Mail\Adapters\ImapAdapter;
use App\Modules\Mail\Contracts\MailAdapter;
use InvalidArgumentException;

/**
 * Picks the adapter for a mailbox's protocol (Mail, AnnotechERP 40). Bound in
 * the container so tests swap in a fake; Graph (Microsoft 365) and POP3 join
 * here when a company needs them (plan 40/01 §7, step 7).
 */
class MailAdapters
{
    public function for(string $protocol): MailAdapter
    {
        return match ($protocol) {
            'imap' => new ImapAdapter,
            default => throw new InvalidArgumentException("No mail adapter for [{$protocol}]."),
        };
    }
}
