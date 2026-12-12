<?php

declare(strict_types=1);

namespace Tests\Unit\Events;

use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Support\Api\RequestMemo;
use App\Support\Events\AgeLines;
use App\Support\Events\EventDetails;
use App\Support\Events\EventInput;
use App\Support\Events\EventPlace;
use App\Support\Events\PricingLevelInput;
use App\Support\Events\SeatsTaken;
use App\Support\Events\WhoCanCome;
use App\Support\Memberships\Money;
use PHPUnit\Framework\TestCase;

/**
 * The events part's values (docs/design.md EVT-5, EVT-6, EVT-28, EVT-29; decisions 11, 15 and 26 of the
 * plan): an event's facts, each of its pricing levels' prices among them, are kept consistent with how a
 * person comes and who it is for; a place holds the
 * one fact its type names; and the seats taken are the sum of every counter, never below none, each
 * counter added once.
 */
final class EventValuesTest extends TestCase
{
    public function test_an_event_nobody_registers_for_is_free_with_no_fee_and_no_limit(): void
    {
        $settled = self::getDetails(EventRegistration::None)->settled('XXX', EventAudience::Everyone);

        $level = $settled->pricingLevels[0];
        $this->assertSame([0, 0, null, null], [$level->memberPrice?->amount, $level->nonmemberPrice?->amount, $level->materialsFee, $settled->seats]);
    }

    public function test_an_event_for_members_or_a_private_one_states_no_nonmembers_price(): void
    {
        foreach ([[EventAudience::Members, false], [EventAudience::Everyone, true]] as [$audience, $private]) {
            $settled = self::getDetails(EventRegistration::Here, $private)->settled('XXX', $audience);
            $level = $settled->pricingLevels[0];
            $this->assertSame([500, null, 100, 6], [$level->memberPrice?->amount, $level->nonmemberPrice, $level->materialsFee?->amount, $settled->seats]);
        }
        $this->assertSame(900, self::getDetails(EventRegistration::Here)->settled('XXX', EventAudience::Everyone)->pricingLevels[0]->nonmemberPrice?->amount);
    }

    public function test_a_class_keeps_none_of_its_courses_facts_and_its_note_is_its_own(): void
    {
        $class = new EventDetails('Sample', 'Text', [1], 7, new WhoCanCome(EventAudience::Everyone, new AgeLines([])), true, false, 'Bring gloves.', EventRegistration::Here, 6, [self::level()], 3600);

        $settled = $class->settled('XXX', EventAudience::Members);

        $this->assertSame([null, null, [], null, null, 7, 'Bring gloves.'], [$settled->title, $settled->description, $settled->categoryKeys, $settled->whoCanCome, $settled->agreementsAsked, $settled->courseKey, $settled->note]);
        $this->assertSame([null, [], null], [$settled->seats, $settled->pricingLevels, $settled->lengthSeconds], 'Its pricing levels, length and seats are its course\'s.');
    }

    public function test_one_rule_leaves_the_prices_and_seats_of_a_general_event_and_of_a_course_alike(): void
    {
        $member = new Money(500, 'XXX');
        $nonmember = new Money(900, 'XXX');
        $fee = new Money(100, 'XXX');
        $amounts = static fn (array $read): array => [$read[0]?->amount, $read[1]?->amount, $read[2]?->amount];

        $this->assertSame([500, 900, 100], $amounts(EventDetails::pricesOf(EventRegistration::Here, false, EventAudience::Everyone, 'XXX', $member, $nonmember, $fee)));
        $this->assertSame([0, 0, null], $amounts(EventDetails::pricesOf(EventRegistration::None, false, EventAudience::Everyone, 'XXX', $member, $nonmember, $fee)));
        $this->assertSame([0, null, null], $amounts(EventDetails::pricesOf(EventRegistration::None, false, EventAudience::Members, 'XXX', $member, $nonmember, $fee)));
        $this->assertSame([500, null, 100], $amounts(EventDetails::pricesOf(EventRegistration::Here, true, EventAudience::Everyone, 'XXX', $member, $nonmember, $fee)));
        $this->assertSame([6, null], [EventDetails::seatsOf(EventRegistration::Here, 6), EventDetails::seatsOf(EventRegistration::None, 6)]);
        $general = self::getDetails(EventRegistration::Here)->settled('XXX', EventAudience::Members)->pricingLevels[0];
        $this->assertSame($amounts(EventDetails::pricesOf(EventRegistration::Here, false, EventAudience::Members, 'XXX', $member, $nonmember, $fee)), [$general->memberPrice?->amount, $general->nonmemberPrice?->amount, $general->materialsFee?->amount]);
    }

    public function test_a_class_is_never_sent_its_courses_prices_or_seats(): void
    {
        $this->assertSame(['seats', 'pricingLevels'], (new EventInput(['note', 'seats', 'pricingLevels', 'registration']))->getCourseDetailsSent());
    }

    public function test_a_place_holds_the_one_fact_its_type_names(): void
    {
        $this->assertTrue((new EventPlace(EventPlaceType::Area))->sameAs(new EventPlace(EventPlaceType::Area)));
        $this->assertFalse((new EventPlace(EventPlaceType::Elsewhere, words: 'The yard'))->sameAs(new EventPlace(EventPlaceType::Elsewhere, words: 'The lot')));
        $this->expectException(\InvalidArgumentException::class);

        new EventPlace(EventPlaceType::Area, 'https://meet.example.org/a');
    }

    public function test_the_seats_taken_are_the_sum_of_every_counter_never_below_none(): void
    {
        $taken = new SeatsTaken(new RequestMemo);
        $this->assertSame([1 => 0, 2 => 0], $taken->of([1, 2]));
        $taken->add('one', static fn (array $keys): array => [1 => 2, 3 => 9], 1);
        $taken->add('two', static fn (array $keys): array => [1 => 1, 2 => -4], 2);

        $this->assertSame([1 => 3, 2 => 0], $taken->of([1, 2]));
        $this->assertSame(3, $taken->statements(), 'The statements every counter states.');
        $this->expectException(\LogicException::class);

        $taken->add('one', static fn (array $keys): array => [], 0);
    }

    public function test_the_seats_taken_of_each_level_are_the_sum_of_every_counter_by_level_never_below_none(): void
    {
        $taken = new SeatsTaken(new RequestMemo);
        $this->assertSame([1 => [], 2 => []], $taken->ofLevels([1, 2]));
        $taken->addByLevel('one', static fn (array $keys): array => [1 => [10 => 2, 11 => 1], 3 => [12 => 9]]);
        $taken->addByLevel('two', static fn (array $keys): array => [1 => [10 => 1, 11 => -4], 2 => [13 => 2]]);

        $this->assertSame([1 => [10 => 3, 11 => 1], 2 => [13 => 2]], $taken->ofLevels([1, 2]));
        $this->expectException(\LogicException::class);

        $taken->addByLevel('one', static fn (array $keys): array => []);
    }

    public function test_the_input_names_only_the_facts_of_an_event(): void
    {
        $this->assertTrue((new EventInput(['title', 'pricingLevels']))->has('pricingLevels'));
        $this->expectException(\InvalidArgumentException::class);

        new EventInput(['status']);
    }

    /**
     * Facts with every price, a fee and a limit.
     *
     * @param  EventRegistration  $registration  How a person comes.
     * @param  bool  $private  Whether it is private.
     */
    private static function getDetails(EventRegistration $registration, bool $private = false): EventDetails
    {
        return new EventDetails('Sample', '', [1], null, new WhoCanCome(EventAudience::Everyone, new AgeLines([])), true, $private, null, $registration, 6, [self::level()], null);
    }

    /**
     * One pricing level with every price and a fee.
     */
    private static function level(): PricingLevelInput
    {
        return new PricingLevelInput(null, null, null, new Money(500, 'XXX'), new Money(900, 'XXX'), new Money(100, 'XXX'), null);
    }
}
