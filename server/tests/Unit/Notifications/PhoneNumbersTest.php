<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Support\Notifications\PhoneNumbers;
use PHPUnit\Framework\TestCase;

/**
 * A phone number as texts compare it (docs/design.md MSG-9): its digits with its leading plus, so the
 * number a person wrote and the one a text transport reports a reply from are one number.
 */
final class PhoneNumbersTest extends TestCase
{
    public function test_a_number_as_a_person_writes_it_and_as_a_transport_reports_it_read_the_same(): void
    {
        $this->assertSame('+15550104477', PhoneNumbers::normalized('+1 (555) 010-4477'));
        $this->assertSame('+15550104477', PhoneNumbers::normalized(' +15550104477 '));
        $this->assertSame('5550104477', PhoneNumbers::normalized('555.010.4477'));
    }

    public function test_text_that_is_no_phone_number_is_none(): void
    {
        $this->assertNull(PhoneNumbers::normalized(''));
        $this->assertNull(PhoneNumbers::normalized('call me'));
        $this->assertNull(PhoneNumbers::normalized('+1 555 01x 4477'));
        $this->assertNull(PhoneNumbers::normalized('12345'));
        $this->assertNull(PhoneNumbers::normalized('+1234567890123456'));
        $this->assertNull(PhoneNumbers::normalized('1+5550104477'));
    }
}
