<?php

declare(strict_types=1);

namespace App\Modules\Mail\Support;

use App\Modules\Mail\Adapters\ImapAdapter;
use App\Modules\Mail\Adapters\Pop3Adapter;
use App\Modules\Mail\Contracts\MailAdapter;
use InvalidArgumentException;

/**
 * Picks the adapter for a mailbox's protocol (Mail, AnnotechERP 40). Bound in
 * the container so tests swap in a fake. POP3 since 2026-12-23 (Norban's
 * Outlook reads POP3 110); Graph (Microsoft 365) joins here when a company
 * needs it (plan 40/01 §7, step 7).
 */
class MailAdapters
{
    public function for(string $protocol): MailAdapter
    {
        return match ($protocol) {
            'imap' => new ImapAdapter,
            'pop3' => new Pop3Adapter,
            default => throw new InvalidArgumentException("No mail adapter for [{$protocol}]."),
        };
    }
}
