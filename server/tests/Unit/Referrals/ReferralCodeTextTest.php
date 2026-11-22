<?php

declare(strict_types=1);

namespace Tests\Unit\Referrals;

use App\Support\Referrals\ReferralCodeText;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedRandomSource;

/**
 * How a referral code is written and read (docs/design.md REF-1, SEC-10): eight characters of Crockford's
 * base32 made of forty random bits, read without regard to case, with I and L read as 1 and O as 0, and
 * nothing else read as a code.
 */
final class ReferralCodeTextTest extends TestCase
{
    public function test_a_code_is_the_forty_random_bits_written_in_crockfords_base32(): void
    {
        $random = new FixedRandomSource;
        $random->queue("\x00\x00\x00\x00\x00");
        $random->queue("\xFF\xFF\xFF\xFF\xFF");
        $random->queue("\x08\x86\x42\x98\xE8");

        $this->assertSame('00000000', ReferralCodeText::make($random));
        $this->assertSame('ZZZZZZZZ', ReferralCodeText::make($random));
        $this->assertSame('12345678', ReferralCodeText::make($random));
        $this->assertMatchesRegularExpression('/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{8}$/', ReferralCodeText::make($random));
    }

    public function test_a_code_is_read_without_regard_to_case_with_look_alike_letters_as_their_digits(): void
    {
        $this->assertSame('AB12CD0E', ReferralCodeText::normalized('ab12cd0e'));
        $this->assertSame('1B11CD0E', ReferralCodeText::normalized('iBlLcdoE'));
        $this->assertSame('AB12CD0E', ReferralCodeText::normalized('AB12-CD0E'), 'A hyphen or a space between groups is no part of it.');
        $this->assertNull(ReferralCodeText::normalized('AB12CD0'), 'Seven characters are no code.');
        $this->assertNull(ReferralCodeText::normalized('AB12CD0EF'), 'Nor are nine.');
        $this->assertNull(ReferralCodeText::normalized('AB12CDUE'), 'U is not in the alphabet.');
        $this->assertNull(ReferralCodeText::normalized(''));
    }
}
