<?php

declare(strict_types=1);

namespace Plugins\WildApricot;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/**
 * An event's description, which the account keeps as HTML (`Details.DescriptionHtml`), as plain text: the
 * tags removed and the entities decoded, a space that does not break a plain space; a paragraph, a
 * heading and a list each apart, with a blank line before and after, and a line break, a list item and a
 * row of a table each a new line; runs of blank lines made one; a link's words kept, with its address
 * after them in brackets where the address is an absolute `http` or `https` one; and a picture, a script,
 * a style and anything else that is not text dropped. Spaces run together as a browser runs them.
 */
final readonly class DescriptionText
{
    /** The elements whose content is never text a person reads. */
    private const array DROPPED = ['head', 'script', 'style', 'img', 'picture', 'svg', 'video', 'audio', 'iframe', 'object', 'embed', 'noscript', 'template', 'canvas', 'map'];

    /** The elements that stand apart, with a blank line before and after. */
    private const array PARAGRAPHS = ['p', 'ul', 'ol', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'table', 'blockquote', 'section', 'article', 'header', 'footer', 'pre', 'hr', 'dl', 'figure'];

    /** The elements that stand on lines of their own. */
    private const array LINES = ['div', 'li', 'tr', 'dt', 'dd', 'figcaption'];

    /** Where a line ends, as the text is put together, before the breaks that meet are joined. */
    private const string LINE_BREAK = "\x01";

    /** Where a paragraph ends, as the text is put together, before the breaks that meet are joined. */
    private const string PARAGRAPH_BREAK = "\x02";

    /**
     * The plain text of some HTML.
     *
     * @param  string  $html  The HTML.
     */
    public static function of(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        $document = HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR, 'UTF-8');
        $body = $document->body;
        if ($body === null) {
            return '';
        }
        // Breaks that meet are one: a paragraph's where any of them is one, else a line's.
        $text = (string) preg_replace_callback('/[ \t]*['.self::LINE_BREAK.self::PARAGRAPH_BREAK.'][ \t'.self::LINE_BREAK.self::PARAGRAPH_BREAK.']*/', static fn (array $run): string => str_contains($run[0], self::PARAGRAPH_BREAK) ? "\n\n" : "\n", str_replace("\u{a0}", ' ', self::textOf($body)));
        $lines = array_map(static fn (string $line): string => trim($line, " \t"), explode("\n", $text));
        $joined = (string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines));

        return trim($joined);
    }

    /**
     * The text of a node and what it holds.
     *
     * @param  Node  $node  The node.
     */
    private static function textOf(Node $node): string
    {
        $text = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof Text) {
                $text .= (string) preg_replace('/[ \t\r\n\f]+/', ' ', $child->data);

                continue;
            }
            if (! $child instanceof Element) {
                continue;
            }
            $name = strtolower($child->localName);
            if (in_array($name, self::DROPPED, true)) {
                continue;
            }
            if ($name === 'br') {
                $text .= "\n";

                continue;
            }
            $inner = self::textOf($child);
            if ($name === 'a') {
                $address = trim((string) $child->getAttribute('href'));
                if (preg_match('#^https?://[^\s]+$#i', $address) === 1) {
                    $inner = trim($inner) === '' ? $address : rtrim($inner).' ('.$address.')';
                }
            }
            $break = match (true) {
                in_array($name, self::PARAGRAPHS, true) => self::PARAGRAPH_BREAK,
                in_array($name, self::LINES, true) => self::LINE_BREAK,
                default => '',
            };
            $text .= $break.$inner.$break;
        }

        return $text;
    }
}
