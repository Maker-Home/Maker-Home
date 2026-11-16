<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Search;

use App\ApiClient\MarkedText;
use App\ApiClient\TextMark;
use App\Support\Search\MarkedPieces;
use App\Support\Search\TextPiece;
use PHPUnit\Framework\TestCase;

/**
 * The places to mark in a search line's text, cut into pieces that put back together are the text
 * exactly, whatever marks the server sent, and drawn as markup with each piece escaped.
 */
final class MarkedPiecesTest extends TestCase
{
    /**
     * A text with marks.
     *
     * @param  string  $text  The text.
     * @param  list<array{0: int, 1: int}>  $marks  Each mark's start and length.
     */
    private static function marked(string $text, array $marks): MarkedText
    {
        return new MarkedText($text, array_map(static fn (array $mark): TextMark => new TextMark($mark[0], $mark[1]), $marks));
    }

    /**
     * The pieces as pairs of text and whether marked.
     *
     * @param  MarkedText  $text  The text.
     * @return list<array{0: string, 1: bool}>
     */
    private static function pieces(MarkedText $text): array
    {
        return array_map(static fn (TextPiece $piece): array => [$piece->text, $piece->marked], MarkedPieces::of($text));
    }

    public function test_a_text_with_no_marks_is_one_piece_and_an_empty_text_is_none(): void
    {
        $this->assertSame([['Open night', false]], self::pieces(self::marked('Open night', [])));
        $this->assertSame([], self::pieces(self::marked('', [[0, 3]])));
    }

    public function test_marks_cut_the_text_in_order_whatever_order_they_came_in(): void
    {
        $this->assertSame(
            [['Open', true], [' ', false], ['night', true], [' in the shop', false]],
            self::pieces(self::marked('Open night in the shop', [[5, 5], [0, 4]])),
        );
    }

    public function test_marks_are_counted_in_characters_so_no_character_is_cut_in_two(): void
    {
        $this->assertSame([['Café ', false], ['crème', true]], self::pieces(self::marked('Café crème', [[5, 5]])));
        $this->assertSame([['Caf', false], ['é', true], [' crème', false]], self::pieces(self::marked('Café crème', [[3, 1]])));
    }

    public function test_a_mark_that_reaches_past_the_end_stops_at_the_end_and_one_past_the_end_marks_nothing(): void
    {
        $this->assertSame([['Wood', false], ['work', true]], self::pieces(self::marked('Woodwork', [[4, 40]])));
        $this->assertSame([['Woodwork', false]], self::pieces(self::marked('Woodwork', [[8, 2], [20, 1]])));
    }

    public function test_a_mark_before_the_text_with_no_length_or_overlapping_the_one_before_repeats_and_drops_nothing(): void
    {
        $this->assertSame([['Wo', true], ['odwork', false]], self::pieces(self::marked('Woodwork', [[-2, 4]])));
        $this->assertSame([['Woodwork', false]], self::pieces(self::marked('Woodwork', [[2, 0], [3, -1]])));
        $this->assertSame([['Wood', true], ['wo', true], ['rk', false]], self::pieces(self::marked('Woodwork', [[0, 4], [2, 4]])));
        $this->assertSame([['Woodwork', true]], self::pieces(self::marked('Woodwork', [[0, 8], [2, 3]])));
    }

    public function test_the_markup_escapes_every_piece_and_marks_the_marked_ones_with_nothing_between(): void
    {
        $html = (string) MarkedPieces::html(self::marked('<b>Fish</b> & "chips"', [[3, 4], [15, 5]]));

        $this->assertSame('&lt;b&gt;<mark>Fish</mark>&lt;/b&gt; &amp; &quot;<mark>chips</mark>&quot;', $html);
    }
}
