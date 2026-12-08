<?php

declare(strict_types=1);

namespace App\Modules\Mail\Support;

/**
 * One folder as the server lists it, with the part it plays (Mail, AnnotechERP 40).
 *
 * The part comes from the server's SPECIAL-USE flag when it sends one
 * (\Sent, \Drafts, \Trash, \Junk), else from the usual names — Dovecot without
 * SPECIAL-USE, Outlook's "Sent Items" / "Deleted Items" / "Junk E-mail".
 */
final class MailFolder
{
    public const KINDS = ['inbox', 'sent', 'drafts', 'trash', 'junk', 'archive', 'other'];

    private const FLAGS = ['\\sent' => 'sent', '\\drafts' => 'drafts', '\\trash' => 'trash', '\\junk' => 'junk', '\\archive' => 'archive'];

    private const NAMES = [
        'sent' => ['sent', 'sent items', 'sent mail', 'sent messages'],
        'drafts' => ['drafts', 'draft'],
        'trash' => ['trash', 'deleted items', 'deleted messages', 'deleted', 'bin'],
        'junk' => ['junk', 'junk e-mail', 'junk email', 'spam', 'bulk mail'],
        'archive' => ['archive', 'archives'],
    ];

    /** @param list<string> $flags */
    public function __construct(
        public readonly string $path,
        public readonly string $name,
        public readonly ?string $delimiter,
        public readonly array $flags,
        public readonly string $kind,
        public readonly bool $selectable,
    ) {}

    /** @param list<string> $flags the server's flags for the folder, any case */
    public static function make(string $path, string $name, ?string $delimiter, array $flags): self
    {
        $lower = array_map(static fn (string $f): string => strtolower($f), $flags);

        return new self($path, $name, $delimiter, $flags, self::kindOf($path, $name, $lower), ! in_array('\\noselect', $lower, true));
    }

    /** @param list<string> $lowerFlags */
    private static function kindOf(string $path, string $name, array $lowerFlags): string
    {
        if (strcasecmp($path, 'INBOX') === 0) {
            return 'inbox';
        }
        foreach (self::FLAGS as $flag => $kind) {
            if (in_array($flag, $lowerFlags, true)) {
                return $kind;
            }
        }
        $plain = strtolower(trim($name));
        foreach (self::NAMES as $kind => $names) {
            if (in_array($plain, $names, true)) {
                return $kind;
            }
        }

        return 'other';
    }
}
