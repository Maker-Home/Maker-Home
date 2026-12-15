<?php

declare(strict_types=1);

namespace App\Support\Documents;

/**
 * Text written in the Markdown of a document ({@see DocumentText::MARKDOWN}) as plain text (docs/design.md
 * EVT-1, EVT-38, CNT-7), for every place that takes plain text: a program's description, and a
 * session's as it ran, as an answer's `descriptionText`, a listing's text and a search's words. Each block (a paragraph, a
 * heading, an item of a list) is one line, a line end inside a paragraph read as a space, and the empty
 * lines left out. The subset's marks are removed: a heading's #, a list's bullet or number, a quote's >, a
 * rule, a heading's underline, emphasis, a link's address and title (its text kept), a link's definition,
 * the angle brackets of an address, a backslash that escapes or ends a line, and an entity, read as the
 * character it stands for. A link is read so only where the reader makes one, of an address that begins
 * http:, https: or mailto:; any other, a picture and everything outside the subset stay exactly as typed,
 * as the reader shows them. This is the one place Markdown is made plain text.
 */
final class MarkdownText
{
    /** A thematic break, which is also a heading's underline of -. */
    private const string RULE = '/^ {0,3}([-*_])(?:[ \t]*\1){2,}[ \t]*$/';

    /** A heading's underline of =. */
    private const string UNDERLINE = '/^ {0,3}=+[ \t]*$/';

    /** A heading of levels 1 to 3, with its closing # marks. */
    private const string HEADING = '/^ {0,3}#{1,3}(?:[ \t]+(.*?))?(?:[ \t]+#+)?[ \t]*$/';

    /** The marks that begin a quote, read again and again. */
    private const string QUOTE = '/^ {0,3}>[ \t]?/';

    /** The mark that begins an item of a list. */
    private const string ITEM = '/^[ \t]*(?:[-*+]|\d{1,9}[.)])(?:[ \t]+|$)/';

    /** A link's definition, which is not drawn. */
    private const string DEFINITION = '/^ {0,3}\[[^\]]+\]:[ \t]*\S+.*$/';

    /** An address a link is made of, as the reader makes one. */
    private const string LINKABLE = '(?:https?|mailto):';

    /**
     * The text as plain text: each block on a line of its own, the subset's marks removed; empty for a
     * text that holds nothing but marks and space.
     *
     * @param  string  $markdown  The text as written.
     */
    public static function plain(string $markdown): string
    {
        $blocks = [];
        $current = null;
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $markdown)) as $line) {
            while (preg_match(self::QUOTE, $line) === 1) {
                $line = (string) preg_replace(self::QUOTE, '', $line, 1);
            }
            if (trim($line) === '') {
                $current = self::close($blocks, $current);

                continue;
            }
            if (preg_match(self::RULE, $line) === 1 || ($current !== null && preg_match(self::UNDERLINE, $line) === 1)) {
                $current = self::close($blocks, $current);

                continue;
            }
            if (preg_match(self::HEADING, $line, $heading) === 1) {
                self::close($blocks, $current);
                $blocks[] = $heading[1] ?? '';
                $current = null;

                continue;
            }
            if (preg_match(self::DEFINITION, $line) === 1) {
                continue;
            }
            if (preg_match(self::ITEM, $line) === 1) {
                self::close($blocks, $current);
                $current = (string) preg_replace(self::ITEM, '', $line, 1);

                continue;
            }
            $current = $current === null ? $line : $current."\n".$line;
        }
        self::close($blocks, $current);

        return implode("\n", array_values(array_filter(array_map(self::inline(...), $blocks), static fn (string $block): bool => $block !== '')));
    }

    /**
     * Add the block being read, if there is one, to the blocks, and say that none is being read.
     *
     * @param  list<string>  $blocks  The blocks read so far.
     * @param  ?string  $current  The block being read.
     */
    private static function close(array &$blocks, ?string $current): null
    {
        if ($current !== null) {
            $blocks[] = $current;
        }

        return null;
    }

    /**
     * One block's text with its inline marks removed, its lines joined by a space.
     *
     * @param  string  $block  The block, its lines ended by a line feed.
     */
    private static function inline(string $block): string
    {
        // A line that ends in a backslash or two spaces breaks there; the break is a space here.
        $text = implode(' ', array_map(static fn (string $line): string => trim((string) preg_replace('/\\\\$/', '', rtrim($line))), explode("\n", $block)));

        // An escaped character is set aside, so no mark is read in it, and put back last. A control
        // character is never in a description, so none is mistaken for one set aside.
        $escaped = [];
        $text = (string) preg_replace_callback('/\\\\([!-\/:-@\[-`{-~])/', static function (array $match) use (&$escaped): string {
            $escaped[] = $match[1];

            return "\x01".(count($escaped) - 1)."\x02";
        }, $text);

        $text = (string) preg_replace('/<('.self::LINKABLE.'[^<>\s]*)>/i', '$1', $text);
        $text = (string) preg_replace('/(?<!!)\[([^\[\]]*)\]\(\s*<?'.self::LINKABLE.'[^()\s]*(?:\([^()\s]*\)[^()\s]*)*>?(?:\s+(?:"[^"]*"|\'[^\']*\'|\([^()]*\)))?\s*\)/i', '$1', $text);
        $text = (string) preg_replace('/(?<!!)\[([^\[\]]+)\]\[[^\[\]]*\]/', '$1', $text);
        $text = (string) preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/u', '$1', $text);
        $text = (string) preg_replace('/(?<![\p{L}\p{N}_])__(?=\S)(.+?)(?<=\S)__(?![\p{L}\p{N}_])/u', '$1', $text);
        $text = (string) preg_replace('/\*(?=\S)(.+?)(?<=\S)\*/u', '$1', $text);
        $text = (string) preg_replace('/(?<![\p{L}\p{N}_])_(?=\S)(.+?)(?<=\S)_(?![\p{L}\p{N}_])/u', '$1', $text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $text = (string) preg_replace_callback('/\x01(\d+)\x02/', static fn (array $match): string => $escaped[(int) $match[1]] ?? '', $text);

        return trim((string) preg_replace('/[ \t]+/', ' ', $text));
    }
}
