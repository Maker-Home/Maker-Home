<?php

declare(strict_types=1);

namespace Tests\Unit\People;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\TiedBy;
use App\Enums\People\NotWorkingReason;
use App\Enums\People\PersonSort;
use App\Enums\RefusalType;
use App\Http\Resources\People\ContactPoint;
use App\Http\Resources\People\EmergencyContact;
use App\Http\Resources\People\PostalAddress;
use App\Http\Resources\People\Suspension;
use App\Models\People\Person;
use App\Models\People\SignInAddressCheck;
use App\Services\People\NoContactDetailsCharge;
use App\Services\People\UnavailableSignInAddressConfirmations;
use App\Support\People\EmergencyContact as EmergencyContactValue;
use App\Support\People\ImportCharge;
use App\Support\People\MergeReference;
use App\Support\People\PostalAddress as PostalAddressValue;
use App\Support\People\ReachablePoint;
use App\Support\PublicId;
use PHPUnit\Framework\TestCase;

final class PeopleAnswersTest extends TestCase
{
    public function test_each_order_of_the_roll_sorts_on_its_column_in_its_direction_and_names_its_field_s_class(): void
    {
        $this->assertSame(['display_name', false, VisibilityClass::Name], [PersonSort::DisplayName->column(), PersonSort::DisplayName->isDescending(), PersonSort::DisplayName->visibility()]);
        $this->assertSame(['display_name', true], [PersonSort::DisplayNameDescending->column(), PersonSort::DisplayNameDescending->isDescending()]);
        $this->assertSame(['legal_name', false, VisibilityClass::Profile], [PersonSort::LegalName->column(), PersonSort::LegalName->isDescending(), PersonSort::LegalName->visibility()]);
        $this->assertSame(['legal_name', true], [PersonSort::LegalNameDescending->column(), PersonSort::LegalNameDescending->isDescending()]);
        $this->assertSame(['created_at', false, VisibilityClass::Admin], [PersonSort::CreatedAt->column(), PersonSort::CreatedAt->isDescending(), PersonSort::CreatedAt->visibility()]);
        $this->assertSame(['created_at', true], [PersonSort::CreatedAtDescending->column(), PersonSort::CreatedAtDescending->isDescending()]);
    }

    public function test_a_way_to_reach_a_person_works_while_it_has_no_reason_not_to(): void
    {
        $pluginId = PublicId::fromText(str_repeat('a', 22));
        $this->assertInstanceOf(PublicId::class, $pluginId);

        $email = ContactPoint::of(new ReachablePoint(Channel::Email, null, null, 'person@example.org', null, null));
        $bounced = ContactPoint::of(new ReachablePoint(Channel::ChatDirectMessage, $pluginId, 'Chat', 'U012345', NotWorkingReason::Bounced, TiedBy::Hand));

        $this->assertTrue($email->working);
        $this->assertNull($email->notWorkingReason);
        $this->assertFalse($bounced->working);
        $this->assertSame(TiedBy::Hand, $bounced->tiedBy);
    }

    public function test_an_address_a_contact_and_a_suspension_are_answered_as_none_when_there_is_none(): void
    {
        $this->assertNull(PostalAddress::of(null));
        $this->assertNull(EmergencyContact::of(null));
        $this->assertNull(Suspension::of(null, null));
        $address = PostalAddress::of(new PostalAddressValue(['1 Sample Street', 'Unit 2'], 'Sample City', 'Sample Region', '00000', 'US'));
        $this->assertSame(['1 Sample Street', 'Unit 2'], $address?->lines);
        $this->assertNull(EmergencyContact::of(new EmergencyContactValue('Sample Contact', '+1 555 010 0000'))?->relationship);
    }

    public function test_the_refusals_the_operations_share_carry_their_codes(): void
    {
        $unknown = MergeReference::unknown('mergedPersonId');

        $this->assertSame(RefusalCode::InChargeElsewhere, ImportCharge::refusal()->code);
        $this->assertSame(RefusalCode::UnknownReference, $unknown->code);
        $this->assertSame(['mergedPersonId' => 'No such person.'], $unknown->fields);
        $this->assertSame(RefusalType::Conflict, RefusalCode::HouseholdConflict->type());
    }

    public function test_the_stand_ins_for_later_parts_answer_that_there_is_nothing_yet(): void
    {
        $person = new Person;

        $this->assertFalse((new NoContactDetailsCharge)->isInChargeElsewhere($person));
        $this->assertSame(RefusalCode::Unavailable, (new UnavailableSignInAddressConfirmations)->ask($person, 'person@example.org', new SignInAddressCheck)->code);
    }
}
