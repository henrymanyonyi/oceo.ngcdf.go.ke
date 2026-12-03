<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Formatted text in a memo (3 December 2026). The editor (components/ui/rich-text) produces HTML; what is stored
 * and printed is only what clean() lets through, whatever the browser sent: paragraphs, headings, bold, italic,
 * underline, lists, tables, and text alignment and indentation as plain style values. No scripts, classes, links,
 * images, event handlers or any other attribute survives.
 *
 * Text saved before the editor existed is plain; isHtml() tells the two apart so old memos read as they always did
 * (toHtml() shows plain text as paragraphs; the memo document keeps its bullets for it).
 */
final class RichText
{
    /** Tags kept as they are. */
    private const KEEP = ['p', 'h3', 'h4', 'ul', 'ol', 'li', 'strong', 'em', 'u', 'br', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'blockquote'];

    /** Tags renamed to their clean equivalent. */
    private const RENAME = ['b' => 'strong', 'i' => 'em', 'h1' => 'h3', 'h2' => 'h3', 'h5' => 'h4', 'h6' => 'h4'];

    /** Tags removed together with everything inside them. */
    private const DROP = ['script', 'style', 'iframe', 'object', 'embed', 'noscript', 'template', 'svg', 'math', 'form', 'textarea', 'select', 'button', 'head', 'title', 'meta', 'link'];

    /** Tags that start a block of their own. */
    private const BLOCKS = ['p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'blockquote'];

    /** Tags whose text-align and indentation are kept. */
    private const STYLED = ['p', 'h3', 'h4', 'li', 'th', 'td', 'blockquote'];

    /** Whether the text holds markup from the editor (as opposed to plain text typed before it existed). */
    public static function isHtml(?string $value): bool
    {
        return $value !== null && preg_match('/<\/?(p|br|ul|ol|li|strong|em|u|b|i|h[1-6]|table|tr|td|th|div|span|blockquote)\b[^>]*>/i', $value) === 1;
    }

    /** What may be stored: clean HTML, or '' when nothing visible was written. Plain text is kept as it is. */
    public static function clean(?string $value): string
    {
        $value = trim((string) $value);
        if ($value === '' || ! self::isHtml($value)) {
            return $value;
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><body><div id="rt-root">'.$value.'</div></body>', LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $dom->getElementById('rt-root');
        $html = $root ? self::children($root) : '';

        // Empty paragraphs at either end are what a cleared editor leaves behind.
        $empty = '(?:<p>(?:\s|&nbsp;|<br>)*</p>\s*)';
        $html = trim((string) preg_replace(["~^{$empty}+~u", "~{$empty}+$~u"], '', trim($html)));

        return self::hasContent($html) ? $html : '';
    }

    /** The text as HTML for showing: clean markup, or plain text as paragraphs, line breaks kept. */
    public static function toHtml(?string $value): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        if (self::isHtml($value)) {
            return self::clean($value);
        }

        return collect(preg_split('/\R{2,}/', $value))
            ->map(fn (string $p) => '<p>'.nl2br(e(trim($p))).'</p>')
            ->implode('');
    }

    /** The words only, for a one-line summary, a hint or a check that something was written. */
    public static function text(?string $value): string
    {
        $value = (string) $value;
        if (! self::isHtml($value)) {
            return trim($value);
        }
        $spaced = preg_replace('/<\/(p|li|h3|h4|tr|blockquote)>|<br\s*\/?>/i', ' ', $value);

        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $spaced), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** Whether anything visible was written: words, or a table. */
    private static function hasContent(string $html): bool
    {
        return str_contains($html, '<table') || trim(str_replace("\u{a0}", ' ', self::text($html))) !== '';
    }

    private static function children(DOMNode $node): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= self::render($child);
        }

        return $out;
    }

    private static function render(DOMNode $node): string
    {
        if ($node->nodeType === XML_TEXT_NODE) {
            return e((string) $node->nodeValue);
        }
        if (! $node instanceof DOMElement) {
            return '';
        }

        $name = strtolower($node->nodeName);
        if (in_array($name, self::DROP, true)) {
            return '';
        }
        $name = self::RENAME[$name] ?? $name;

        if ($name === 'br') {
            return '<br>';
        }

        // A div is a paragraph unless it holds blocks of its own, when it only groups them.
        if ($name === 'div') {
            $holdsBlocks = false;
            foreach ($node->childNodes as $c) {
                if ($c instanceof DOMElement && in_array(strtolower($c->nodeName), self::BLOCKS, true)) {
                    $holdsBlocks = true;
                    break;
                }
            }
            if ($holdsBlocks) {
                return self::children($node);
            }
            $name = 'p';
        }

        if (! in_array($name, self::KEEP, true)) {
            return self::children($node); // span, font, a, img…: the words stay, the element goes
        }

        // A table, row or list can hold only its own parts.
        $inner = self::children($node);

        return "<{$name}".(in_array($name, self::STYLED, true) ? self::style($node) : '').">{$inner}</{$name}>";
    }

    /** Only text-align and the left indent, as plain values. */
    private static function style(DOMElement $node): string
    {
        $style = (string) $node->getAttribute('style');
        $keep = [];

        if (preg_match('/text-align\s*:\s*(left|center|right|justify)\b/i', $style, $m)) {
            $keep[] = 'text-align: '.strtolower($m[1]);
        }
        if (preg_match('/(?:margin|padding)-left\s*:\s*(\d+(?:\.\d+)?)\s*(px|pt|em)\b/i', $style, $m)) {
            $points = match (strtolower($m[2])) {
                'px' => (float) $m[1] * 0.75,
                'em' => (float) $m[1] * 12,
                default => (float) $m[1],
            };
            if ($points > 0) {
                $keep[] = 'margin-left: '.min(144, (int) round($points)).'pt';
            }
        }

        return $keep === [] ? '' : ' style="'.implode('; ', $keep).'"';
    }
}
