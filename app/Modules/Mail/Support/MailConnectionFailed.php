<?php

declare(strict_types=1);

namespace App\Modules\Mail\Support;

use RuntimeException;
use Throwable;

/**
 * A mail server could not be reached, refused the login, or showed a
 * certificate that is not the pinned one (Mail, AnnotechERP 40). `reason`
 * is what the screens and the Sync Monitor show; the server's own text stays
 * in the message for the log.
 */
final class MailConnectionFailed extends RuntimeException
{
    public const UNREACHABLE = 'unreachable';

    public const LOGIN = 'login';

    public const CERTIFICATE = 'certificate';

    public function __construct(public readonly string $reason, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
