<?php

declare(strict_types=1);

namespace App\Modules\Mail\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * A mail's HTML made safe to show (Mail, AnnotechERP 40, step 3; plan 40/01 §4):
 *
 *  - only known tags and attributes stay; script, forms, frames, objects,
 *    SVG, base and meta go with what they hold; every on* handler goes;
 *  - links: http, https and mailto only, opening in a new tab without a referrer;
 *  - pictures from the internet (and CSS url()) are held back until the
 *    reader asks for them — a tracking pixel tells the sender the mail was
 *    opened; the count held back is returned for the "Show pictures" bar;
 *  - the mail's own pictures (cid:) come in as data: URIs.
 *
 * The screen then shows it in a sandboxed iframe with no scripts — two walls.
 */
final class MailHtml
{
    private const TAGS = [
        'a', 'abbr', 'address', 'b', 'bdi', 'bdo', 'big', 'blockquote', 'br', 'caption', 'center', 'cite', 'code', 'col', 'colgroup', 'dd', 'del', 'dfn', 'div',
        'dl', 'dt', 'em', 'font', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'i', 'img', 'ins', 'kbd', 'li', 'mark', 'ol', 'p', 'pre', 'q', 's', 'samp', 'small',
        'span', 'strike', 'strong', 'style', 'sub', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'tt', 'u', 'ul', 'wbr', 'section', 'article',
        'header', 'footer', 'main', 'figure', 'figcaption',
    ];

    /** Dropped with everything inside them. */
    private const DROP = ['script', 'noscript', 'head', 'title', 'meta', 'link', 'base', 'object', 'embed', 'iframe', 'frame', 'frameset', 'applet', 'form', 'input',
        'button', 'select', 'textarea', 'option', 'svg', 'math', 'template', 'audio', 'video', 'source', 'track', 'canvas', 'dialog', 'portal'];

    private const ATTRS = [
        'align', 'valign', 'width', 'height', 'bgcolor', 'color', 'border', 'cellpadding', 'cellspacing', 'colspan', 'rowspan', 'dir', 'lang', 'title', 'alt',
        'face', 'size', 'style', 'href', 'src', 'start', 'type', 'span', 'nowrap', 'abbr', 'scope', 'headers', 'cite', 'datetime',
    ];

    private int $blocked = 0;

    /**
     * @param  array<string, string>  $inline  content id (without <>) => data: URI of the mail's own picture
     * @return array{html: string, blocked: int}
     */
    public static function clean(string $html, array $inline = [], bool $remote = false): array
    {
        $self = new self;
        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="__mail">'.$html.'</div>', LIBXML_NONET | LIBXML_HTML_NODEFDTD | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $doc->getElementById('__mail');
        if ($root === null) {
            return ['html' => '', 'blocked' => 0];
        }
        $self->walk($root, $inline, $remote);
        $out = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $doc->saveHTML($child);
        }

        return ['html' => $out, 'blocked' => $self->blocked];
    }

    /** @param array<string, string> $inline */
    private function walk(DOMNode $node, array $inline, bool $remote): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE) {
                $node->removeChild($child);

                continue;
            }
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, self::DROP, true)) {
                $node->removeChild($child);

                continue;
            }
            if (! in_array($tag, self::TAGS, true)) {
                // Unknown tag (html, body, o:p …): keep what it holds, lose the tag.
                $this->walk($child, $inline, $remote);
                while ($child->firstChild !== null) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);

                continue;
            }
            if ($tag === 'style') {
                $child->textContent = $this->css($child->textContent, $remote);

                continue;
            }
            $this->attributes($child, $tag, $inline, $remote);
            $this->walk($child, $inline, $remote);
        }
    }

    /** @param array<string, string> $inline */
    private function attributes(DOMElement $el, string $tag, array $inline, bool $remote): void
    {
        foreach (iterator_to_array($el->attributes) as $attr) {
            $name = strtolower($attr->name);
            if (! in_array($name, self::ATTRS, true)) {
                $el->removeAttribute($attr->name);
            }
        }
        if ($el->hasAttribute('style')) {
            $el->setAttribute('style', $this->css($el->getAttribute('style'), $remote));
        }
        if ($tag === 'a') {
            $href = trim($el->getAttribute('href'));
            if ($href !== '' && ! preg_match('#^(https?:|mailto:)#i', $href)) {
                $el->removeAttribute('href');
            } elseif ($href !== '') {
                $el->setAttribute('target', '_blank');
                $el->setAttribute('rel', 'noopener noreferrer');
            }
        } else {
            $el->removeAttribute('href');
        }
        if ($tag === 'img') {
            $src = trim($el->getAttribute('src'));
            if (preg_match('#^cid:(.+)$#i', $src, $m)) {
                $cid = trim(rawurldecode($m[1]), '<> ');
                isset($inline[$cid]) ? $el->setAttribute('src', $inline[$cid]) : $el->removeAttribute('src');
            } elseif (preg_match('#^https?:#i', $src)) {
                if (! $remote) {
                    $el->removeAttribute('src');
                    $el->setAttribute('alt', $el->getAttribute('alt') ?: ' ');
                    $this->blocked++;
                }
            } elseif (! preg_match('#^data:image/(png|jpe?g|gif|webp);#i', $src)) {
                $el->removeAttribute('src');
            }
        } else {
            $el->removeAttribute('src');
        }
    }

    /** CSS without script, imports or (until asked for) pictures from the internet. */
    private function css(string $css, bool $remote): string
    {
        $css = preg_replace('/@import[^;]*;?/i', '', $css) ?? '';
        $css = preg_replace('/expression\s*\(|javascript:|behavior\s*:|-moz-binding/i', '', $css) ?? '';
        if (! $remote) {
            $css = preg_replace_callback('/url\s*\(\s*([\'"]?)\s*(https?:[^)\'"]*)\1\s*\)/i', function (): string {
                $this->blocked++;

                return 'none';
            }, $css) ?? '';
        }
        $css = preg_replace('/url\s*\(\s*([\'"]?)\s*(?!https?:|data:image\/)[^)]*\)/i', 'none', $css) ?? '';

        // position:fixed would let a mail draw over the screen around it.
        return preg_replace('/position\s*:\s*fixed/i', 'position:static', $css) ?? '';
    }
}
