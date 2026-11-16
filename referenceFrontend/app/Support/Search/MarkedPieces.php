<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\ApiClient\MarkedText;
use App\ApiClient\TextMark;
use Illuminate\Support\HtmlString;

/**
 * Cuts a search line's text into pieces at the places the server gave to mark, counted in characters.
 * The pieces, put back together, are the text exactly. A mark that starts before the text or past its
 * end, has no length, or overlaps the one before it is drawn only for the part that lies in the text and
 * after the mark before; a mark that reaches past the end stops at the end. So a wrong mark never cuts a
 * character in two, never repeats a piece and never drops one.
 */
final class MarkedPieces
{
    /**
     * The pieces of a text, in order.
     *
     * @param  MarkedText  $text  The text with its marks.
     * @return list<TextPiece> No piece is empty; a text with no marks is one piece, unmarked, and an
     *                         empty text is none.
     */
    public static function of(MarkedText $text): array
    {
        $length = mb_strlen($text->text, 'UTF-8');
        $marks = $text->marks;
        usort($marks, static fn (TextMark $first, TextMark $second): int => $first->start <=> $second->start);
        $pieces = [];
        $at = 0;
        foreach ($marks as $mark) {
            $start = max($at, $mark->start);
            $end = min($length, $mark->start + $mark->length);
            if ($end <= $start) {
                continue;
            }
            if ($start > $at) {
                $pieces[] = new TextPiece(mb_substr($text->text, $at, $start - $at, 'UTF-8'), false);
            }
            $pieces[] = new TextPiece(mb_substr($text->text, $start, $end - $start, 'UTF-8'), true);
            $at = $end;
        }
        if ($at < $length) {
            $pieces[] = new TextPiece(mb_substr($text->text, $at, null, 'UTF-8'), false);
        }

        return $pieces;
    }

    /**
     * The text as markup: each piece escaped, each marked piece in a `<mark>`, with nothing between the
     * pieces, so the text reads as it was written. A template writes it with `{{ }}`, which leaves markup
     * made here as it is.
     *
     * @param  MarkedText  $text  The text with its marks.
     */
    public static function html(MarkedText $text): HtmlString
    {
        $html = '';
        foreach (self::of($text) as $piece) {
            $escaped = htmlspecialchars($piece->text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
            $html .= $piece->marked ? '<mark>'.$escaped.'</mark>' : $escaped;
        }

        return new HtmlString($html);
    }
}
