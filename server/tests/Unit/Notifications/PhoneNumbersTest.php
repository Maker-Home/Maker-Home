<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Support\Notifications\PhoneNumbers;
use App\Support\Notifications\TextSettings;
use PHPUnit\Framework\TestCase;
use Tests\Support\StaticSettings;

/**
 * A phone number in the one form texts keep it in (docs/design.md MSG-9): E.164, so the number a person
 * wrote, with its country code or without it, and the one a text transport reports a reply from are one
 * number.
 */
final class PhoneNumbersTest extends TestCase
{
    public function test_a_number_as_a_person_writes_it_and_as_a_transport_reports_it_read_the_same(): void
    {
        $numbers = self::numbers('1');

        $this->assertSame('+15550104477', $numbers->toE164('+1 (555) 010-4477'));
        $this->assertSame('+15550104477', $numbers->toE164(' +15550104477 '));
        $this->assertSame('+15550104477', $numbers->toE164('001 555 010 4477'));
    }

    public function test_a_number_written_without_its_country_code_takes_the_one_the_settings_give(): void
    {
        $this->assertSame('+15550104477', self::numbers('1')->toE164('555 010 4477'));
        $this->assertSame('+15550104477', self::numbers('1')->toE164('555.010.4477'));
        $this->assertSame('+447700900123', self::numbers('44')->toE164('07700 900123'), 'The trunk prefix is dropped.');
    }

    public function test_a_number_written_without_its_country_code_is_no_number_while_the_settings_give_none(): void
    {
        $numbers = self::numbers('');

        $this->assertNull($numbers->toE164('555 010 4477'));
        $this->assertSame('+15550104477', $numbers->toE164('+1 555 010 4477'));
    }

    public function test_what_is_no_phone_number_is_not_read_as_one(): void
    {
        $numbers = self::numbers('1');

        $this->assertNull($numbers->toE164(''));
        $this->assertNull($numbers->toE164('call me'));
        $this->assertNull($numbers->toE164('+1 555 01x 4477'));
        $this->assertNull($numbers->toE164('+1234567'));
        $this->assertNull($numbers->toE164('+1234567890123456'));
        $this->assertNull($numbers->toE164('1+5550104477'));
        $this->assertNull($numbers->toE164('+0 555 010 4477'), 'No country code begins with 0.');
    }

    public function test_a_country_code_is_one_to_three_digits_or_none(): void
    {
        $this->assertNull(TextSettings::countryCodeProblem(''));
        $this->assertNull(TextSettings::countryCodeProblem('1'));
        $this->assertNull(TextSettings::countryCodeProblem('353'));
        $this->assertNotNull(TextSettings::countryCodeProblem('+1'));
        $this->assertNotNull(TextSettings::countryCodeProblem('01'));
        $this->assertNotNull(TextSettings::countryCodeProblem('1234'));
        $this->assertNotNull(TextSettings::countryCodeProblem(1));
    }

    /**
     * The reader of numbers, with a country code for a number written without one.
     *
     * @param  string  $countryCode  The setting's value.
     */
    private static function numbers(string $countryCode): PhoneNumbers
    {
        return new PhoneNumbers(new StaticSettings([TextSettings::COUNTRY_CODE => $countryCode]));
    }
}
