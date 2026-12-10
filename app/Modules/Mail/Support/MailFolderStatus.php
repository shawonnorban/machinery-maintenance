<?php

declare(strict_types=1);

namespace App\Modules\Mail\Support;

/**
 * A folder's counts and UID markers (Mail, AnnotechERP 40). Sync reads these
 * first and leaves the folder alone when UIDNEXT has not moved (plan 40/01
 * §3.4); a changed UIDVALIDITY means the folder's UIDs were renumbered and
 * it is matched again from scratch.
 */
final class MailFolderStatus
{
    public function __construct(
        public readonly int $messages,
        public readonly ?int $unseen,
        public readonly ?int $uidNext,
        public readonly ?int $uidValidity,
        public readonly ?int $highestModSeq = null,
    ) {}

    /** @param array<string, mixed> $raw webklex's STATUS / EXAMINE answer, keys in any case */
    public static function fromServer(array $raw): self
    {
        $raw = array_change_key_case($raw, CASE_LOWER);
        $int = static fn (string $key): ?int => isset($raw[$key]) && is_numeric($raw[$key]) ? (int) $raw[$key] : null;

        return new self($int('messages') ?? $int('exists') ?? 0, $int('unseen'), $int('uidnext'), $int('uidvalidity'), $int('highestmodseq'));
    }
}
