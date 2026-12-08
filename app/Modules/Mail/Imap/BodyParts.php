<?php

declare(strict_types=1);

namespace App\Modules\Mail\Imap;

/**
 * BODYSTRUCTURE → the parts sync needs, each with its IMAP section
 * (Mail, AnnotechERP 40, step 2): the plain and HTML text to show, and
 * everything else as attachments — inline pictures (cid:) included, a
 * forwarded mail (message/rfc822) as one .eml.
 *
 * Shapes (RFC 3501 §7.4.2): a multipart is a list of parts then its subtype;
 * a basic part is [type, subtype, params, id, description, encoding, size, …]
 * where text/* adds lines at 7 and message/rfc822 adds envelope, body, lines
 * at 7–9 — which moves where the disposition sits.
 */
final class BodyParts
{
    /** @var array{text: ?array<string, mixed>, html: ?array<string, mixed>, attachments: list<array<string, mixed>>} */
    private array $out = ['text' => null, 'html' => null, 'attachments' => []];

    /**
     * @param  array<int, mixed>  $structure
     * @return array{text: ?array<string, mixed>, html: ?array<string, mixed>, attachments: list<array<string, mixed>>}
     */
    public static function of(array $structure): array
    {
        $self = new self;
        $self->walk($structure, '', true);

        return $self->out;
    }

    /** @param array<int, mixed> $node */
    private function walk(array $node, string $section, bool $top): void
    {
        if (isset($node[0]) && is_array($node[0])) {
            $n = 0;
            foreach ($node as $child) {
                if (! is_array($child)) {
                    break; // the subtype and extension data follow the parts
                }
                $n++;
                $this->walk($child, $section === '' ? (string) $n : $section.'.'.$n, false);
            }

            return;
        }
        $this->leaf($node, $section === '' ? '1' : $section);
    }

    /** @param array<int, mixed> $node */
    private function leaf(array $node, string $section): void
    {
        $type = strtolower((string) ($node[0] ?? 'text'));
        $subtype = strtolower((string) ($node[1] ?? 'plain'));
        $params = self::pairs($node[2] ?? null);
        $at = match (true) {
            $type === 'text' => 9,
            $type === 'message' && $subtype === 'rfc822' => 11,
            default => 8,
        };
        $disposition = is_array($node[$at] ?? null) ? $node[$at] : null;
        $dispType = strtolower((string) ($disposition[0] ?? ''));
        $dispParams = self::pairs($disposition[1] ?? null);
        $filename = self::rfc2231($dispParams['filename*'] ?? $params['name*'] ?? null)
            ?? Mime::words($dispParams['filename'] ?? $params['name'] ?? null);
        $contentId = isset($node[3]) && is_string($node[3]) ? trim($node[3], '<> ') : null;

        $part = [
            'section' => $section, 'mime' => $type.'/'.$subtype, 'charset' => $params['charset'] ?? null,
            'encoding' => strtolower((string) ($node[5] ?? '7bit')), 'size' => (int) ($node[6] ?? 0),
            'filename' => $filename, 'content_id' => $contentId,
        ];

        $isBody = $type === 'text' && in_array($subtype, ['plain', 'html'], true) && $dispType !== 'attachment' && $filename === null;
        if ($isBody && $this->out[$subtype === 'html' ? 'html' : 'text'] === null) {
            $this->out[$subtype === 'html' ? 'html' : 'text'] = $part;

            return;
        }
        if ($type === 'message' && $subtype === 'rfc822' && $filename === null) {
            $part['filename'] = 'forwarded.eml';
        }
        $part['is_inline'] = $contentId !== null && $dispType !== 'attachment' && $type === 'image';
        $part['filename'] ??= $part['is_inline'] ? 'image-'.$section.'.'.$subtype : 'part-'.$section;
        $this->out['attachments'][] = $part;
    }

    /** RFC 2231: utf-8''%E0%A6%AA%E0%A6%BF.pdf → the name in UTF-8 (Bangla file names come this way). */
    private static function rfc2231(?string $value): ?string
    {
        if ($value === null || ! preg_match("/^([^']*)'[^']*'(.*)$/s", $value, $m)) {
            return null;
        }

        return Mime::utf8(rawurldecode($m[2]), $m[1] ?: 'UTF-8');
    }

    /** @return array<string, string> lower-case keys */
    private static function pairs(mixed $list): array
    {
        $out = [];
        if (is_array($list)) {
            for ($i = 0; $i + 1 < count($list); $i += 2) {
                $out[strtolower((string) $list[$i])] = (string) $list[$i + 1];
            }
        }

        return $out;
    }
}
