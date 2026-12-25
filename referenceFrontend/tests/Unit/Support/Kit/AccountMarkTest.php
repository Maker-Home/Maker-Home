<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Kit;

use App\Support\Kit\AccountMark;
use PHPUnit\Framework\TestCase;

/**
 * The account mark is the first letters of the first two words of the name, and none for a name with no letter or no
 * name.
 */
final class AccountMarkTest extends TestCase
{
    public function test_the_mark_is_the_first_letters_of_the_first_two_words(): void
    {
        $this->assertSame('SP', AccountMark::initials('Sample Person'));
        $this->assertSame('SP', AccountMark::initials('  sample   person third '));
        $this->assertSame('ÉS', AccountMark::initials('émile sample'));
        $this->assertSame('S', AccountMark::initials('Sample'));
        $this->assertSame('SP', AccountMark::initials('(Sample) Person'));
    }

    public function test_a_name_with_no_letter_or_no_name_gives_no_mark(): void
    {
        $this->assertSame('', AccountMark::initials(null));
        $this->assertSame('', AccountMark::initials('   '));
        $this->assertSame('', AccountMark::initials('42 ?'));
    }
}
