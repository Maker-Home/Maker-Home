<?php

declare(strict_types=1);

namespace Tests\Unit\Events;

use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Support\EventGround\AgeLines;
use App\Support\EventGround\WhoCanCome;
use App\Support\Events\EventFacts;
use App\Support\Events\EventInput;
use App\Support\Events\EventPlace;
use App\Support\Events\SeatsTaken;
use App\Support\Memberships\Money;
use PHPUnit\Framework\TestCase;

/**
 * The events part's values (docs/design.md EVT-5, EVT-6, EVT-28, EVT-29; decisions 11, 15 and 26 of the
 * plan): an event's facts are kept consistent with how a person comes and who it is for; a place holds the
 * one fact its type names; and the seats taken are the sum of every counter, never below none, each
 * counter added once.
 */
final class EventValuesTest extends TestCase
{
    public function test_an_event_nobody_registers_for_is_free_with_no_fee_and_no_limit(): void
    {
        $settled = self::facts(EventRegistration::None)->settled('XXX', EventAudience::Everyone);

        $this->assertSame([0, 0, null, null], [$settled->memberPrice?->amount, $settled->nonmemberPrice?->amount, $settled->materialsFee, $settled->seats]);
    }

    public function test_an_event_signed_up_for_elsewhere_states_no_price_and_no_limit(): void
    {
        $settled = self::facts(EventRegistration::Elsewhere)->settled('XXX', EventAudience::Everyone);

        $this->assertSame([null, null, null, null], [$settled->memberPrice, $settled->nonmemberPrice, $settled->materialsFee, $settled->seats]);
    }

    public function test_an_event_for_members_or_a_private_one_states_no_nonmembers_price(): void
    {
        foreach ([[EventAudience::Members, false], [EventAudience::Everyone, true]] as [$audience, $private]) {
            $settled = self::facts(EventRegistration::Here, $private)->settled('XXX', $audience);
            $this->assertSame([500, null, 100, 6], [$settled->memberPrice?->amount, $settled->nonmemberPrice, $settled->materialsFee?->amount, $settled->seats]);
        }
        $this->assertSame(900, self::facts(EventRegistration::Here)->settled('XXX', EventAudience::Everyone)->nonmemberPrice?->amount);
    }

    public function test_a_class_keeps_none_of_its_courses_facts_and_its_note_is_its_own(): void
    {
        $class = new EventFacts('Sample', 'Text', [1], 7, new WhoCanCome(EventAudience::Everyone, new AgeLines([])), true, false, 'Bring gloves.', EventRegistration::Here, 6, new Money(500, 'XXX'), new Money(900, 'XXX'), new Money(100, 'XXX'), 3600);

        $settled = $class->settled('XXX', EventAudience::Members);

        $this->assertSame([null, null, [], null, null, 7, 'Bring gloves.'], [$settled->title, $settled->description, $settled->categoryKeys, $settled->whoCanCome, $settled->agreementsAsked, $settled->courseKey, $settled->note]);
        $this->assertSame([null, null, null, null, null], [$settled->seats, $settled->memberPrice, $settled->nonmemberPrice, $settled->materialsFee, $settled->lengthSeconds], 'Its prices, fee, length and seats are its course\'s.');
    }

    public function test_one_rule_leaves_the_prices_and_seats_of_a_general_event_and_of_a_course_alike(): void
    {
        $member = new Money(500, 'XXX');
        $nonmember = new Money(900, 'XXX');
        $fee = new Money(100, 'XXX');
        $amounts = static fn (array $read): array => [$read[0]?->amount, $read[1]?->amount, $read[2]?->amount, $read[3]];

        $this->assertSame([500, 900, 100, 6], $amounts(EventFacts::pricesAndSeats(EventRegistration::Here, false, EventAudience::Everyone, 'XXX', $member, $nonmember, $fee, 6)));
        $this->assertSame([0, 0, null, null], $amounts(EventFacts::pricesAndSeats(EventRegistration::None, false, EventAudience::Everyone, 'XXX', $member, $nonmember, $fee, 6)));
        $this->assertSame([0, null, null, null], $amounts(EventFacts::pricesAndSeats(EventRegistration::None, false, EventAudience::Members, 'XXX', $member, $nonmember, $fee, 6)));
        $this->assertSame([null, null, null, null], $amounts(EventFacts::pricesAndSeats(EventRegistration::Elsewhere, false, EventAudience::Everyone, 'XXX', $member, $nonmember, $fee, 6)));
        $this->assertSame([500, null, 100, 6], $amounts(EventFacts::pricesAndSeats(EventRegistration::Here, true, EventAudience::Everyone, 'XXX', $member, $nonmember, $fee, 6)));
        $general = self::facts(EventRegistration::Here)->settled('XXX', EventAudience::Members);
        $this->assertSame($amounts(EventFacts::pricesAndSeats(EventRegistration::Here, false, EventAudience::Members, 'XXX', $member, $nonmember, $fee, 6)), [$general->memberPrice?->amount, $general->nonmemberPrice?->amount, $general->materialsFee?->amount, $general->seats]);
    }

    public function test_a_class_is_never_sent_its_courses_prices_or_seats(): void
    {
        $this->assertSame(['seats', 'prices.member', 'prices.nonmember', 'prices.materialsFee'], (new EventInput(['note', 'seats', 'prices.member', 'prices.nonmember', 'prices.materialsFee', 'registration']))->courseFactsSent());
    }

    public function test_a_place_holds_the_one_fact_its_type_names(): void
    {
        $this->assertTrue((new EventPlace(EventPlaceType::Area, 4))->sameAs(new EventPlace(EventPlaceType::Area, 4)));
        $this->assertFalse((new EventPlace(EventPlaceType::Area, 4))->sameAs(new EventPlace(EventPlaceType::Area, 5)));
        $this->expectException(\InvalidArgumentException::class);

        new EventPlace(EventPlaceType::Online, 4, 'https://meet.example.org/a');
    }

    public function test_the_seats_taken_are_the_sum_of_every_counter_never_below_none(): void
    {
        $taken = new SeatsTaken;
        $this->assertSame([1 => 0, 2 => 0], $taken->of([1, 2]));
        $taken->add('one', static fn (array $keys): array => [1 => 2, 3 => 9], 1);
        $taken->add('two', static fn (array $keys): array => [1 => 1, 2 => -4], 2);

        $this->assertSame([1 => 3, 2 => 0], $taken->of([1, 2]));
        $this->assertSame(3, $taken->statements(), 'The statements every counter states.');
        $this->expectException(\LogicException::class);

        $taken->add('one', static fn (array $keys): array => [], 0);
    }

    public function test_the_input_names_only_the_facts_of_an_event(): void
    {
        $this->assertTrue((new EventInput(['title', 'prices.member']))->has('prices.member'));
        $this->expectException(\InvalidArgumentException::class);

        new EventInput(['status']);
    }

    /**
     * Facts with every price, a fee and a limit.
     *
     * @param  EventRegistration  $registration  How a person comes.
     * @param  bool  $private  Whether it is private.
     */
    private static function facts(EventRegistration $registration, bool $private = false): EventFacts
    {
        return new EventFacts('Sample', '', [1], null, new WhoCanCome(EventAudience::Everyone, new AgeLines([])), true, $private, null, $registration, 6, new Money(500, 'XXX'), new Money(900, 'XXX'), new Money(100, 'XXX'), null);
    }
}
