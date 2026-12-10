<?php

declare(strict_types=1);

namespace App\Modules\Mail\Imap;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * The decoding mail needs (Mail, AnnotechERP 40, step 2): RFC 2047 words in
 * subjects and names, transfer encodings, charsets to UTF-8, ENVELOPE
 * addresses and dates. Written here because the image's iconv (musl) knows
 * few charsets; mbstring does the converting.
 */
final class Mime
{
    /** "=?UTF-8?B?...?= rest" → UTF-8 text; spaces between two encoded words go, as RFC 2047 §6.2 says. */
    public static function words(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = preg_replace('/(=\?[^?]+\?[BbQq]\?[^?]*\?=)\s+(?==\?)/', '$1', $value) ?? $value;
        $out = preg_replace_callback('/=\?([^?*]+)(?:\*[^?]+)?\?([BbQq])\?([^?]*)\?=/', static function (array $m): string {
            $bytes = strtoupper($m[2]) === 'B'
                ? (string) base64_decode($m[3], false)
                : quoted_printable_decode(str_replace('_', ' ', $m[3]));

            return self::utf8($bytes, $m[1]);
        }, $value);

        return self::utf8((string) $out, 'UTF-8');
    }

    /** A part's bytes as sent → its content (base64 / quoted-printable / as is). */
    public static function transfer(string $raw, ?string $encoding): string
    {
        return match (strtolower((string) $encoding)) {
            'base64' => (string) base64_decode(preg_replace('/\s+/', '', $raw) ?? '', false),
            'quoted-printable' => quoted_printable_decode($raw),
            default => $raw,
        };
    }

    /** Bytes in a charset → valid UTF-8; an unknown charset is read as Windows-1252, the usual culprit. */
    public static function utf8(string $bytes, ?string $charset): string
    {
        $charset = strtoupper(trim((string) $charset, " \"'"));
        $charset = match ($charset) {
            '', 'US-ASCII', 'ASCII', 'UTF8' => 'UTF-8',
            'LATIN1' => 'ISO-8859-1',
            default => $charset,
        };
        if ($charset === 'UTF-8' && mb_check_encoding($bytes, 'UTF-8')) {
            return $bytes;
        }
        try {
            $out = mb_convert_encoding($bytes, 'UTF-8', $charset === 'UTF-8' ? 'Windows-1252' : $charset);
        } catch (Throwable) {
            $out = mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }

        return is_string($out) ? $out : '';
    }

    /**
     * ENVELOPE address list → [{name, email}].
     *
     * @return list<array{name: ?string, email: string}>
     */
    public static function addresses(mixed $list): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $a) {
            if (! is_array($a) || ($a[2] ?? null) === null) {
                continue; // a group's start or end marker
            }
            $email = strtolower(trim((string) $a[2]).(($a[3] ?? null) !== null ? '@'.trim((string) $a[3]) : ''));
            $name = self::words(isset($a[0]) ? (string) $a[0] : null);
            $out[] = ['name' => $name !== null && $name !== '' ? trim($name, " \"'") : null, 'email' => $email];
        }

        return $out;
    }

    public static function date(?string $value): ?CarbonImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $clean = trim(preg_replace('/\s*\([^)]*\)\s*$/', '', $value) ?? $value);
        try {
            return CarbonImmutable::parse($clean)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    /** Plain text from HTML for the preview and search: no tags, scripts or styles, entities read, spaces folded. */
    public static function textOf(string $html): string
    {
        $html = preg_replace('#<(script|style|head)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $html = preg_replace('#<(br|/p|/div|/tr|/li|/h\d)\b[^>]*>#i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace("/[ \t\x{00A0}]+/u", ' ', preg_replace("/\n\s*\n+/u", "\n\n", $text) ?? $text) ?? $text);
    }

    /** The first ~200 characters of the text, on one line, without quoted replies. */
    public static function preview(string $text): string
    {
        // /u: without it \R takes the byte 0x85 for a line end, and Bangla has it inside letters (অ = E0 A6 85).
        $lines = array_filter(preg_split('/\R/u', $text) ?: [], static fn (string $l): bool => ! str_starts_with(ltrim($l), '>'));
        $flat = trim(preg_replace('/\s+/u', ' ', implode(' ', $lines)) ?? '');

        return mb_strlen($flat) > 200 ? mb_substr($flat, 0, 199).'…' : $flat;
    }
}
