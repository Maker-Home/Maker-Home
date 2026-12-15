<?php

declare(strict_types=1);

namespace App\Support\Documents;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/**
 * HTML as Markdown of the subset a document's text is written in ({@see DocumentText::MARKDOWN}), and of
 * nothing beyond it (docs/design.md CNT-7, MIG-6): what an outside system keeps as HTML, such as an
 * session's description, read so that its headings, lists, emphasis and links stand.
 *
 * Paragraphs stand apart with a blank line between them, and a line break inside one is a backslash at
 * the line's end. A heading of levels 1 to 3 keeps its level, and a deeper one is of level 3. Bulleted
 * lists (`- `) and numbered lists (`1. `, from the list's own first number) keep their nesting, a nested
 * list indented under its item. Emphasis (`em`, `i`) is `*words*` and bold (`strong`, `b`) `**words**`. A
 * block quote is `> `, a horizontal rule `---`. A link whose address begins `http:`, `https:` or `mailto:`
 * is `[words](address)`; one with any other address keeps its words alone. A `div`, a row of a table, a
 * term or a definition is a line of its own, and the cells of a row stand side by side. A picture, a
 * script, a style, a frame and everything else that is not text is dropped, entities are decoded, a space
 * that does not break is a plain space, spaces run together as a browser runs them, and runs of blank
 * lines are made one.
 *
 * Text is never drawn as markup: a character the subset would read as a mark is escaped with a backslash,
 * as CommonMark escapes it (`\`, `*`, `_`, `[`, `]`, `<`, an `&` that would begin an entity, and `#`, `>`,
 * `-`, `+`, `=` or a number's `.` or `)` at a line's start). A bare `http` or `https` address in the text
 * is left as it is, since the subset makes it a link. A character a document's body does not take
 * ({@see PlainDocumentText::body()}) is dropped, a line or paragraph separator read as a space.
 */
final readonly class HtmlToMarkdown
{
    /** The elements whose content is never text a person reads. */
    private const array DROPPED = ['head', 'script', 'style', 'img', 'picture', 'svg', 'video', 'audio', 'iframe', 'object', 'embed', 'noscript', 'template', 'canvas', 'map', 'title', 'meta', 'link', 'input', 'button', 'select', 'textarea'];

    /** The elements that stand apart as blocks of their own, their content read as it comes. */
    private const array BLOCKS = ['p', 'section', 'article', 'header', 'footer', 'main', 'nav', 'aside', 'address', 'pre', 'dl', 'figure', 'table', 'details', 'summary', 'form', 'fieldset', 'center'];

    /** The elements that stand on lines of their own inside a paragraph. */
    private const array LINES = ['div', 'tr', 'dt', 'dd', 'figcaption', 'li', 'caption'];

    /** The cells of a row, which stand side by side. */
    private const array CELLS = ['td', 'th'];

    /** The headings, by their level in HTML. */
    private const array HEADINGS = ['h1' => 1, 'h2' => 2, 'h3' => 3, 'h4' => 4, 'h5' => 5, 'h6' => 6];

    /** The deepest heading the subset holds. */
    private const int DEEPEST_HEADING = 3;

    /** The elements of emphasis, by the mark each is written with. */
    private const array EMPHASIS = ['em' => '*', 'i' => '*', 'strong' => '**', 'b' => '**'];

    /** Where a line ends inside a paragraph, as the text is put together. */
    private const string BREAK = "\x01";

    /** An address a link is made of, as the subset makes one. */
    private const string LINKABLE = '/^(?:https?|mailto):\S+$/i';

    /** A bare address in the text, which the subset makes a link and which is left as it is. */
    private const string BARE_ADDRESS = '#(https?://\S+)#i';

    /** The characters a document's body does not take, a tab and a line's end being whitespace already. */
    private const string NOT_TAKEN = '/[\x{00}-\x{08}\x{0B}\x{0C}\x{0E}-\x{1F}\x{7F}-\x{9F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** What begins a list's item, a heading, a quote or a rule where it opens a line of text. */
    private const string LINE_START_MARK = '/^(?:([#>+=-])|(\d{1,9})([.)]))/';

    /**
     * Some HTML as Markdown of the subset.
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

        return self::joined(self::blocksOf($body));
    }

    /**
     * The blocks of Markdown the content of a node makes, in order.
     *
     * @param  Node  $node  The node.
     * @return list<string>
     */
    private static function blocksOf(Node $node): array
    {
        $blocks = [];
        $line = '';
        self::walk($node, $blocks, $line);
        self::flush($blocks, $line);

        return $blocks;
    }

    /**
     * Read what a node holds into the blocks made so far and the paragraph being put together.
     *
     * @param  Node  $node  The node.
     * @param  list<string>  $blocks  The blocks made so far; added to.
     * @param  string  $line  The paragraph being put together, its lines ended by {@see BREAK}; added to.
     */
    private static function walk(Node $node, array &$blocks, string &$line): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof Text) {
                $line .= self::escaped(self::spaced($child->data));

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
                $line .= self::BREAK;

                continue;
            }
            if (isset(self::EMPHASIS[$name]) || $name === 'a') {
                $line .= self::inline($child);

                continue;
            }
            if (in_array($name, self::CELLS, true)) {
                self::walk($child, $blocks, $line);
                $line .= ' ';

                continue;
            }
            if (in_array($name, self::LINES, true)) {
                $line .= self::BREAK;
                self::walk($child, $blocks, $line);
                $line .= self::BREAK;

                continue;
            }
            if (isset(self::HEADINGS[$name])) {
                self::flush($blocks, $line);
                $words = self::oneLine(self::inlineOf($child));
                if ($words !== '') {
                    $blocks[] = str_repeat('#', min(self::HEADINGS[$name], self::DEEPEST_HEADING)).' '.str_replace('#', '\\#', $words);
                }

                continue;
            }
            if ($name === 'hr') {
                self::flush($blocks, $line);
                $blocks[] = '---';

                continue;
            }
            if ($name === 'blockquote') {
                self::flush($blocks, $line);
                $quoted = self::joined(self::blocksOf($child));
                if ($quoted !== '') {
                    $blocks[] = implode("\n", array_map(static fn (string $text): string => $text === '' ? '>' : '> '.$text, explode("\n", $quoted)));
                }

                continue;
            }
            if ($name === 'ul' || $name === 'ol') {
                self::flush($blocks, $line);
                $list = self::listOf($child, $name === 'ol');
                if ($list !== '') {
                    $blocks[] = $list;
                }

                continue;
            }
            if (in_array($name, self::BLOCKS, true)) {
                self::flush($blocks, $line);
                self::walk($child, $blocks, $line);
                self::flush($blocks, $line);

                continue;
            }
            self::walk($child, $blocks, $line);
        }
    }

    /**
     * A list as Markdown: each item its mark and its blocks, a later line of an item indented under its
     * first, the items one to a line.
     *
     * @param  Element  $list  The `ul` or `ol`.
     * @param  bool  $numbered  Whether it is numbered.
     */
    private static function listOf(Element $list, bool $numbered): string
    {
        $start = trim((string) $list->getAttribute('start'));
        $number = $numbered && preg_match('/^\d{1,9}$/', $start) === 1 ? (int) $start : 1;
        $items = [];
        foreach ($list->childNodes as $child) {
            if (! $child instanceof Element || in_array(strtolower($child->localName), self::DROPPED, true)) {
                continue;
            }
            $blocks = self::blocksOf($child);
            if ($blocks === []) {
                continue;
            }
            $text = $blocks[0];
            for ($index = 1; $index < count($blocks); $index++) {
                $text .= (self::isList($blocks[$index]) ? "\n" : "\n\n").$blocks[$index];
            }
            $mark = $numbered ? $number.'. ' : '- ';
            $indent = str_repeat(' ', strlen($mark));
            $lines = explode("\n", $text);
            $written = [$mark.array_shift($lines)];
            foreach ($lines as $more) {
                $written[] = $more === '' ? '' : $indent.$more;
            }
            $items[] = implode("\n", $written);
            $number++;
        }

        return implode("\n", $items);
    }

    /**
     * Whether a block is a list this class wrote: text never opens a line with a list's mark, since it is
     * escaped there.
     *
     * @param  string  $block  The block.
     */
    private static function isList(string $block): bool
    {
        return preg_match('/^(?:- |\d{1,9}\. )/', $block) === 1;
    }

    /**
     * An emphasis or a link, as its mark and its words.
     *
     * @param  Element  $element  The `em`, `i`, `strong`, `b` or `a`.
     */
    private static function inline(Element $element): string
    {
        $name = strtolower($element->localName);
        $words = self::inlineOf($element);
        if ($name === 'a') {
            $address = trim((string) $element->getAttribute('href'));
            if (preg_match(self::LINKABLE, $address) !== 1) {
                return $words;
            }
            $shown = self::oneLine($words);

            return '['.($shown === '' ? self::escaped($address) : $shown).']('.self::address($address).')';
        }
        if (trim(str_replace(self::BREAK, '', $words)) === '') {
            return $words;
        }
        $mark = self::EMPHASIS[$name];
        // A mark of emphasis holds no space on its inner side, or it is no mark.
        $inner = trim($words, ' '.self::BREAK);
        $before = substr($words, 0, strlen($words) - strlen(ltrim($words, ' '.self::BREAK)));
        $after = substr($words, strlen(rtrim($words, ' '.self::BREAK)));

        return $before.$mark.$inner.$mark.$after;
    }

    /**
     * The words an element holds, on one paragraph's lines: emphasis and links as marks, and anything
     * that would stand apart a line of its own.
     *
     * @param  Element  $element  The element.
     */
    private static function inlineOf(Element $element): string
    {
        $text = '';
        foreach ($element->childNodes as $child) {
            if ($child instanceof Text) {
                $text .= self::escaped(self::spaced($child->data));

                continue;
            }
            if (! $child instanceof Element) {
                continue;
            }
            $name = strtolower($child->localName);
            if (in_array($name, self::DROPPED, true)) {
                continue;
            }
            $text .= match (true) {
                $name === 'br' => self::BREAK,
                isset(self::EMPHASIS[$name]), $name === 'a' => self::inline($child),
                in_array($name, self::CELLS, true) => self::inlineOf($child).' ',
                in_array($name, [...self::BLOCKS, ...self::LINES, 'ul', 'ol', 'blockquote', 'hr'], true), isset(self::HEADINGS[$name]) => self::BREAK.self::inlineOf($child).self::BREAK,
                default => self::inlineOf($child),
            };
        }

        return $text;
    }

    /**
     * End the paragraph being put together, adding it to the blocks where it holds any words.
     *
     * @param  list<string>  $blocks  The blocks made so far; added to.
     * @param  string  $line  The paragraph; emptied.
     */
    private static function flush(array &$blocks, string &$line): void
    {
        $lines = [];
        foreach (explode(self::BREAK, $line) as $text) {
            $text = trim((string) preg_replace('/ {2,}/', ' ', $text), ' ');
            if ($text !== '') {
                $lines[] = (string) preg_replace(self::LINE_START_MARK, '$2\\\\$1$3', $text, 1);
            }
        }
        $line = '';
        if ($lines !== []) {
            $blocks[] = implode("\\\n", $lines);
        }
    }

    /**
     * Blocks joined, a blank line between each, runs of blank lines made one.
     *
     * @param  list<string>  $blocks  The blocks.
     */
    private static function joined(array $blocks): string
    {
        return trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n\n", $blocks)));
    }

    /**
     * Words of one line: a line's end inside them a space.
     *
     * @param  string  $words  The words, which may hold {@see BREAK}.
     */
    private static function oneLine(string $words): string
    {
        return trim((string) preg_replace('/ {2,}/', ' ', str_replace(self::BREAK, ' ', $words)));
    }

    /**
     * A text node's characters as a browser runs them: whitespace, a space that does not break and a line
     * or paragraph separator each a space and run together, and a character a body does not take dropped.
     *
     * @param  string  $data  The text.
     */
    private static function spaced(string $data): string
    {
        $taken = (string) preg_replace(self::NOT_TAKEN, '', $data);

        return (string) preg_replace('/[ \t\r\n\f\x{a0}\x{2028}\x{2029}]+/u', ' ', $taken);
    }

    /**
     * Text with each character the subset would read as a mark escaped, a bare address left as it is.
     *
     * @param  string  $text  The text, its spaces run together.
     */
    private static function escaped(string $text): string
    {
        $parts = preg_split(self::BARE_ADDRESS, $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        $written = '';
        foreach ($parts === false ? [$text] : $parts as $index => $part) {
            $written .= $index % 2 === 1 ? $part : (string) preg_replace(['/([\\\\*_\[\]<])/', '/&(?=#?[A-Za-z0-9]+;)/'], ['\\\\$1', '\\\\&'], $part);
        }

        return $written;
    }

    /**
     * A link's address as it is written inside the brackets: a space, a bracket or an angle bracket
     * escaped as an address carries it.
     *
     * @param  string  $address  The address.
     */
    private static function address(string $address): string
    {
        return strtr($address, [' ' => '%20', '(' => '%28', ')' => '%29', '<' => '%3C', '>' => '%3E']);
    }
}
