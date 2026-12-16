<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Addresses;

use App\Support\Addresses\Words;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The words of a title in an address (docs/design.md POR-24): lowercase letters and digits with a hyphen
 * between the words, an accent written as its plain letter, nothing where nothing is left, and a long title
 * cut between two words at 80 characters.
 */
final class WordsTest extends TestCase
{
    /**
     * A title and its words.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function titles(): array
    {
        return [
            'spaces' => ['  Laser   cutter basics ', 'laser-cutter-basics'],
            'punctuation' => ['Wood lathe: turning (part 2)!', 'wood-lathe-turning-part-2'],
            'accents' => ['Crème brûlée à la Señora', 'creme-brulee-a-la-senora'],
            'nothing left' => ['!!! ???', ''],
            'empty' => ['', ''],
        ];
    }

    #[DataProvider('titles')]
    public function test_a_title_is_written_as_lowercase_words_with_hyphens(string $title, string $words): void
    {
        $this->assertSame($words, Words::of($title));
    }

    public function test_a_long_title_is_cut_between_two_words_at_the_length(): void
    {
        $words = Words::of(str_repeat('woodworking ', 10));

        $this->assertLessThanOrEqual(Words::LENGTH, strlen($words));
        $this->assertSame(rtrim(str_repeat('woodworking-', 6), '-'), $words, 'The cut falls between two words, with no hyphen left at the end.');
        $this->assertSame(str_repeat('a', Words::LENGTH), Words::of(str_repeat('a', 100)), 'One word longer than the length is cut at it.');
    }
}
