<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Addresses;

use App\Support\Addresses\Description;
use PHPUnit\Framework\TestCase;

/**
 * The sentence a public page gives a search engine (docs/design.md POR-24): the description's first
 * sentence, cut between two words at 160 characters with an ellipsis, or the given words where it is empty.
 */
final class DescriptionTest extends TestCase
{
    public function test_the_first_sentence_is_the_description(): void
    {
        $this->assertSame('Three hours at the bench.', Description::of("Three hours at the bench.\nBring closed shoes.", 'Sample class.'));
    }

    public function test_a_long_sentence_is_cut_between_two_words_with_an_ellipsis(): void
    {
        $sentence = Description::of(str_repeat('word ', 60), 'Sample class.');

        $this->assertLessThanOrEqual(Description::LENGTH, mb_strlen($sentence));
        $this->assertStringEndsWith('word…', $sentence);
    }

    public function test_an_empty_description_gives_the_words_given(): void
    {
        $this->assertSame('Sample class.', Description::of(" \n ", 'Sample class.'));
        $this->assertSame('Sample class.', Description::of(null, 'Sample class.'));
    }
}
