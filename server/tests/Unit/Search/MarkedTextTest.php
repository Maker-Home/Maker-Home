<?php

declare(strict_types=1);

namespace Tests\Unit\Search;

use App\Support\Search\MarkedText;
use App\Support\Search\SearchMark;
use Database\Fixtures\Samples\CertificationSamples;
use PHPUnit\Framework\TestCase;

/**
 * The marks of a line's text (docs/design.md ADM-13): each word of the text that begins with a word given
 * is marked, as far as the word given reaches, counted in characters, without regard to case; and marks
 * that pass the end, overlap or are out of order are refused.
 */
final class MarkedTextTest extends TestCase
{
    public function test_each_word_that_begins_with_a_word_given_is_marked_as_far_as_it_reaches(): void
    {
        $marked = MarkedText::marking('Café Makers meet, maker night', ['mak', 'NIGHT']);

        $this->assertEquals([new SearchMark(5, 3), new SearchMark(18, 3), new SearchMark(24, 5)], $marked->marks, 'Places count characters, not bytes, and the case does not matter.');
        $this->assertSame('Café Makers meet, maker night', $marked->text);
    }

    public function test_the_longest_word_given_is_marked_where_two_match(): void
    {
        $this->assertEquals([new SearchMark(0, 5)], MarkedText::marking('Maker', ['ma', 'maker'])->marks);
    }

    public function test_no_word_given_marks_nothing_and_marks_out_of_bounds_are_refused(): void
    {
        $this->assertSame([], MarkedText::marking('Laser', [])->marks);
        $this->assertSame([], MarkedText::marking('Laser', ['||'])->marks, 'A word with no letter marks nothing.');

        $this->expectException(\InvalidArgumentException::class);
        new MarkedText('Laser', [new SearchMark(3, 4)]);
    }

    public function test_marks_that_overlap_are_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MarkedText(CertificationSamples::CERTIFICATIONS['laserCutter'][0], [new SearchMark(0, 5), new SearchMark(3, 2)]);
    }
}
