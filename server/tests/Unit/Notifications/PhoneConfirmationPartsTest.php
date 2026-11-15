<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Enums\Notifications\Channel;
use App\Enums\Notifications\TextNotice;
use App\Models\People\Person;
use App\Support\Notifications\PhoneConfirmationNotice;
use App\Support\Notifications\PhoneConfirmationSettings;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\StandingPhoneCode;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The small parts of confirming a phone number (docs/design.md SEC-14, MSG-9): a code stands while it is
 * unused, unended and short of its wrong answers; a text to one number is a recipient of its own; and the
 * notice that carries the code is a text alone, asked for, that cannot be switched off and keeps its code
 * secret.
 */
final class PhoneConfirmationPartsTest extends TestCase
{
    public function test_a_code_stands_while_it_is_unused_unended_and_short_of_its_wrong_answers(): void
    {
        $now = CarbonImmutable::now('UTC');
        $code = static fn (int $wrong, bool $used, int $endsIn): StandingPhoneCode => new StandingPhoneCode(1, 'codeId', 2, 'number', 'code', $now->addSeconds($endsIn), $wrong, $used);

        $this->assertTrue($code(0, false, 60)->standsAt($now));
        $this->assertTrue($code(PhoneConfirmationSettings::MOST_WRONG_ANSWERS - 1, false, 60)->standsAt($now));
        $this->assertFalse($code(PhoneConfirmationSettings::MOST_WRONG_ANSWERS, false, 60)->standsAt($now));
        $this->assertFalse($code(0, true, 60)->standsAt($now));
        $this->assertFalse($code(0, false, 0)->standsAt($now));
    }

    public function test_a_text_to_one_number_is_a_recipient_of_its_own(): void
    {
        $person = new Person;
        $person->public_id = 'personPublicIdOfTwentyTwo';

        $this->assertNotSame(Recipient::person($person)->identity(), Recipient::personAtNumber($person, '+15550104477')->identity());
        $this->assertNotSame(Recipient::personAtNumber($person, '+15550104478')->identity(), Recipient::personAtNumber($person, '+15550104477')->identity());
        $this->assertSame('person:personPublicIdOfTwentyTwo:', Recipient::person($person)->identity(), 'A recipient with no number keeps the identity it had.');
    }

    public function test_the_notice_that_carries_the_code_is_a_text_alone_asked_for_and_secret(): void
    {
        $entry = PhoneConfirmationNotice::entry();

        $this->assertSame([Channel::Text], $entry->channels);
        $this->assertTrue(TextNotice::allows($entry->key));
        $this->assertTrue($entry->askedFor);
        $this->assertFalse($entry->canBeTurnedOff);
        $this->assertSame(['code'], $entry->secretParameters);
        $this->assertNotContains('code', $entry->plainParameters());
    }
}
