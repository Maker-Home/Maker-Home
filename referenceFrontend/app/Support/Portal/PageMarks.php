<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\Enums\PageBlockType;
use App\Enums\PagePieceType;

/**
 * A page's text read into blocks and pieces by the fixed set of marks the server defines for it
 * (docs/design.md POR-15, SEC-19; the contract's description of a page's body): a line that begins with
 * one to three # and a space is a heading; a line that begins with "- " is an item of a list; *text* is
 * emphasis; [text](address) is a link, made only of an address that begins http:, https: or mailto:;
 * [text](file:<id>) is a file of the page, and ![text](file:<id>) a picture, each only for an id among the
 * page's own files. Everything else is text, exactly as it was typed, markup included, and a template
 * writes every piece escaped: nothing the writer typed becomes markup of its own.
 */
final class PageMarks
{
    /** The inline marks, in the order they are tried at one place. */
    private const string INLINE = '/(?<picture>!\[(?<pictureText>[^\]\n]*)\]\(file:(?<pictureId>[A-Za-z0-9]+)\))'
        .'|(?<file>\[(?<fileText>[^\]\n]*)\]\(file:(?<fileId>[A-Za-z0-9]+)\))'
        .'|(?<link>\[(?<linkText>[^\]\n]*)\]\((?<address>[^\s)]+)\))'
        .'|(?<emphasis>\*(?<emphasisText>[^*\n]+)\*)/u';

    /** The beginnings of an address a link is made of. */
    private const string LINKABLE = '/^(https?:|mailto:)/i';

    /**
     * The text in blocks.
     *
     * @param  string  $body  The page's text, every line ended by a line feed.
     * @param  list<string>  $fileIds  The ids of the page's own files.
     * @return list<PageBlock>
     */
    public static function blocks(string $body, array $fileIds): array
    {
        $blocks = [];
        // The block being gathered, its type and its lines so far; a heading is never gathered.
        $open = null;
        $lines = [];
        foreach (explode("\n", rtrim($body, "\n")) as $line) {
            $heading = preg_match('/^(#{1,3}) (.*)$/u', $line, $marks) === 1;
            $type = match (true) {
                $heading => PageBlockType::Heading,
                str_starts_with($line, '- ') => PageBlockType::ItemList,
                trim($line) === '' => null,
                default => PageBlockType::Paragraph,
            };
            if ($open !== null && $type !== $open) {
                $blocks[] = new PageBlock($open, $lines);
                $open = null;
                $lines = [];
            }
            if ($type === PageBlockType::Heading) {
                $blocks[] = new PageBlock(PageBlockType::Heading, [self::pieces($marks[2], $fileIds)], strlen($marks[1]));
            } elseif ($type !== null) {
                $open = $type;
                $lines[] = self::pieces($type === PageBlockType::ItemList ? substr($line, 2) : $line, $fileIds);
            }
        }
        if ($open !== null) {
            $blocks[] = new PageBlock($open, $lines);
        }

        return $blocks;
    }

    /**
     * One line in pieces.
     *
     * @param  string  $line  The line.
     * @param  list<string>  $fileIds  The ids of the page's own files.
     * @return list<PagePiece>
     */
    public static function pieces(string $line, array $fileIds): array
    {
        $pieces = [];
        $text = '';
        $at = 0;
        preg_match_all(self::INLINE, $line, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        foreach ($matches as $match) {
            [$whole, $offset] = $match[0];
            $text .= substr($line, $at, $offset - $at);
            $at = $offset + strlen((string) $whole);
            $piece = self::piece($match, $fileIds);
            if ($piece === null) {
                $text .= $whole;

                continue;
            }
            if ($text !== '') {
                $pieces[] = new PagePiece(PagePieceType::Text, $text);
                $text = '';
            }
            $pieces[] = $piece;
        }
        $text .= substr($line, $at);
        if ($text !== '') {
            $pieces[] = new PagePiece(PagePieceType::Text, $text);
        }

        return $pieces;
    }

    /**
     * The piece one mark makes; null where it makes none, and is text as typed: a link to an address of
     * another sort, or a file that is not the page's.
     *
     * @param  array<int|string, array{0: ?string, 1: int}>  $match  The match, each group with its offset.
     * @param  list<string>  $fileIds  The ids of the page's own files.
     */
    private static function piece(array $match, array $fileIds): ?PagePiece
    {
        $group = static fn (string $name): ?string => $match[$name][0] ?? null;
        if ($group('picture') !== null) {
            $id = (string) $group('pictureId');

            return in_array($id, $fileIds, true) ? new PagePiece(PagePieceType::Picture, (string) $group('pictureText'), null, $id) : null;
        }
        if ($group('file') !== null) {
            $id = (string) $group('fileId');

            return in_array($id, $fileIds, true) ? new PagePiece(PagePieceType::File, (string) $group('fileText'), null, $id) : null;
        }
        if ($group('link') !== null) {
            $address = (string) $group('address');

            return preg_match(self::LINKABLE, $address) === 1 ? new PagePiece(PagePieceType::Link, (string) $group('linkText'), $address) : null;
        }

        return new PagePiece(PagePieceType::Emphasis, (string) $group('emphasisText'));
    }
}
