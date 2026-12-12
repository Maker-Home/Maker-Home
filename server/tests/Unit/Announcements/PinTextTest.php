<?php

declare(strict_types=1);

namespace Tests\Unit\Announcements;

use App\Enums\Announcements\PinFit;
use App\Support\Announcements\PinText;
use PHPUnit\Framework\TestCase;

/**
 * What a pinned destination should hold (docs/design.md MSG-12): the text held before, whole, then each
 * current announcement oldest first, joined by " | ", the first that does not fit cut with an ellipsis and
 * the rest left out, every character counted as one.
 */
final class PinTextTest extends TestCase
{
    public function test_with_nothing_held_before_the_first_announcement_has_no_separator_in_front(): void
    {
        $text = PinText::of('', [['id' => 1, 'short' => 'Shop closed']], 250);

        $this->assertSame('Shop closed', $text->text);
        $this->assertSame(PinFit::Whole, $text->fit(1));
    }

    public function test_two_that_fit_are_joined_after_the_text_held_before(): void
    {
        $text = PinText::of('Welcome', [['id' => 1, 'short' => 'One'], ['id' => 2, 'short' => 'Two']], 250);

        $this->assertSame('Welcome | One | Two', $text->text);
        $this->assertSame(PinFit::Whole, $text->fit(1));
        $this->assertSame(PinFit::Whole, $text->fit(2));
        $this->assertSame('Two', $text->part(2));
    }

    public function test_the_second_is_cut_with_an_ellipsis_and_the_third_left_out(): void
    {
        // "Hi | One | " is 11 characters, leaving 8 of the 19: seven of "Second one", its end trimmed, and the ellipsis.
        $text = PinText::of('Hi', [['id' => 1, 'short' => 'One'], ['id' => 2, 'short' => 'Second one'], ['id' => 3, 'short' => 'Third']], 19);

        $this->assertSame('Hi | One | Second…', $text->text);
        $this->assertSame(PinFit::Cut, $text->fit(2));
        $this->assertSame('Second…', $text->part(2));
        $this->assertSame(PinFit::LeftOut, $text->fit(3));
        $this->assertNull($text->part(3));
    }

    public function test_one_is_left_out_whole_where_less_than_two_characters_are_left(): void
    {
        // "Held | " is 7 characters, leaving 1 of the 8: room for the ellipsis alone.
        $text = PinText::of('Held', [['id' => 1, 'short' => 'Announcement'], ['id' => 2, 'short' => 'x']], 8);

        $this->assertSame('Held', $text->text);
        $this->assertSame(PinFit::LeftOut, $text->fit(1));
        $this->assertSame(PinFit::LeftOut, $text->fit(2));
    }

    public function test_a_text_held_before_past_the_most_is_kept_whole_and_every_announcement_left_out(): void
    {
        $text = PinText::of('A long description', [['id' => 1, 'short' => 'One']], 10);

        $this->assertSame('A long description', $text->text);
        $this->assertSame(PinFit::LeftOut, $text->fit(1));
    }

    public function test_with_no_announcement_it_is_the_text_held_before(): void
    {
        $this->assertSame('Welcome', PinText::of('Welcome', [], 250)->text);
        $this->assertSame('', PinText::of('', [], 250)->text);
    }

    public function test_two_byte_letters_and_emoji_count_as_one_character_each(): void
    {
        $fits = PinText::of('é', [['id' => 1, 'short' => 'Café 🎉']], 10);
        $cut = PinText::of('é', [['id' => 1, 'short' => '🎉🎉🎉🎉🎉🎉🎉']], 10);

        $this->assertSame('é | Café 🎉', $fits->text);
        $this->assertSame(PinFit::Whole, $fits->fit(1));
        $this->assertSame('é | 🎉🎉🎉🎉🎉…', $cut->text);
        $this->assertSame(10, mb_strlen($cut->text));
    }
}
