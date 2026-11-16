<?php

declare(strict_types=1);

namespace Tests\Unit\MailingLists;

use App\Enums\MailingLists\MailingListType;
use App\Enums\Notifications\Channel;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\People\Person;
use App\Support\MailingLists\MailingListChange;
use App\Support\MailingLists\MailingListNotices;
use App\Support\MailingLists\MailingListWriting;
use App\Support\Notifications\Recipient;
use App\Support\PeopleSets\PeopleSetChoice;
use PHPUnit\Framework\TestCase;

/**
 * The mailing lists part's values (docs/design.md MSG-3, SEC-14): a list's type and its set agree; a change
 * that takes a list into this system's charge alone changes nothing else; an address alone is a recipient
 * of its own, told from a person at the same address; and the notice that asks for a sign-up to be
 * confirmed goes by email alone, with its link secret.
 */
final class MailingListValuesTest extends TestCase
{
    public function test_a_computed_list_names_a_set_and_a_subscribed_one_none(): void
    {
        $set = new PeopleSetChoice(PeopleSetKey::GoodStanding);

        $this->assertSame($set, (new MailingListWriting('Members', '', MailingListType::Computed, $set, false))->set);
        $this->assertNull((new MailingListWriting('News', '', MailingListType::Subscribed, null, true))->set);
        $this->expectException(\InvalidArgumentException::class);
        new MailingListWriting('Members', '', MailingListType::Computed, null, false);
    }

    public function test_a_computed_list_is_never_open_to_the_public(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MailingListWriting('Members', '', MailingListType::Computed, new PeopleSetChoice(PeopleSetKey::GoodStanding), true);
    }

    public function test_taking_a_list_into_charge_alone_changes_nothing_of_the_list(): void
    {
        $this->assertFalse((new MailingListChange(takeIntoCharge: true))->changesTheList());
        $this->assertTrue((new MailingListChange(name: 'Renamed', takeIntoCharge: true))->changesTheList());
        $this->assertTrue((new MailingListChange(retire: true))->changesTheList());
        $this->assertTrue((new MailingListChange(openToPublic: false))->changesTheList());
    }

    public function test_an_address_alone_is_a_recipient_of_its_own(): void
    {
        $alone = Recipient::address('Someone@Example.org');
        $person = new Person;
        $person->public_id = 'SamplePersonId00000000';

        $this->assertTrue($alone->isAddressAlone());
        $this->assertNull($alone->person);
        $this->assertSame('address:someone@example.org', $alone->identity());
        $this->assertNotSame($alone->identity(), Recipient::personAt($person, 'someone@example.org')->identity());
        $this->assertFalse(Recipient::personAt($person, 'someone@example.org')->isAddressAlone());
        $this->assertFalse(Recipient::person($person)->isAddressAlone());
    }

    public function test_the_sign_up_notice_goes_by_email_alone_with_its_link_secret(): void
    {
        [$entry] = MailingListNotices::entries();

        $this->assertSame(MailingListNotices::CONFIRM_SUBSCRIPTION, $entry->key);
        $this->assertSame([Channel::Email], $entry->channels);
        $this->assertSame(['link'], $entry->secretParameters);
        $this->assertFalse($entry->askedFor, 'It is no link a person asked for, so the do-not-send list holds it.');
        $this->assertStringNotContainsString('{address}', $entry->defaults[0]->body);
    }
}
