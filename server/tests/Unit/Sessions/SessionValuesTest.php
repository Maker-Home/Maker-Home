<?php

declare(strict_types=1);

namespace Tests\Unit\Sessions;

use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionRegistration;
use App\Support\Api\RequestMemo;
use App\Support\Memberships\Money;
use App\Support\Sessions\SeatsTaken;
use App\Support\Sessions\SessionDetails;
use App\Support\Sessions\SessionInput;
use App\Support\Sessions\SessionPlace;
use PHPUnit\Framework\TestCase;

/**
 * The sessions part's values (docs/design.md EVT-5, EVT-6, EVT-28, EVT-29; decisions 11, 15 and 26 of the
 * plan): each pricing level's prices are kept consistent with how a person comes and who it is for; a
 * session's input names only its own facts; a place holds the
 * one fact its type names; and the seats taken are the sum of every counter, never below none, each
 * counter added once.
 */
final class SessionValuesTest extends TestCase
{
    public function test_a_session_nobody_registers_for_is_free_with_no_fee_and_no_limit(): void
    {
        $prices = SessionDetails::pricesOf(SessionRegistration::None, false, ProgramAudience::Everyone, 'XXX', new Money(500, 'XXX'), new Money(900, 'XXX'), new Money(100, 'XXX'));

        $this->assertSame([0, 0, null, null], [$prices[0]?->amount, $prices[1]?->amount, $prices[2], SessionDetails::seatsOf(SessionRegistration::None, 6)]);
    }

    public function test_a_session_for_members_or_a_private_one_states_no_nonmembers_price(): void
    {
        $member = new Money(500, 'XXX');
        $nonmember = new Money(900, 'XXX');
        $fee = new Money(100, 'XXX');
        $amounts = static fn (array $read): array => [$read[0]?->amount, $read[1]?->amount, $read[2]?->amount];

        $this->assertSame([500, 900, 100], $amounts(SessionDetails::pricesOf(SessionRegistration::Here, false, ProgramAudience::Everyone, 'XXX', $member, $nonmember, $fee)));
        $this->assertSame([0, null, null], $amounts(SessionDetails::pricesOf(SessionRegistration::None, false, ProgramAudience::Members, 'XXX', $member, $nonmember, $fee)));
        $this->assertSame([500, null, 100], $amounts(SessionDetails::pricesOf(SessionRegistration::Here, true, ProgramAudience::Everyone, 'XXX', $member, $nonmember, $fee)));
        $this->assertSame([6, null], [SessionDetails::seatsOf(SessionRegistration::Here, 6), SessionDetails::seatsOf(SessionRegistration::None, 6)]);
    }

    public function test_a_place_holds_the_one_fact_its_type_names(): void
    {
        $this->assertTrue((new SessionPlace(SessionPlaceType::Area))->sameAs(new SessionPlace(SessionPlaceType::Area)));
        $this->assertFalse((new SessionPlace(SessionPlaceType::Elsewhere, words: 'The yard'))->sameAs(new SessionPlace(SessionPlaceType::Elsewhere, words: 'The lot')));
        $this->expectException(\InvalidArgumentException::class);

        new SessionPlace(SessionPlaceType::Area, 'https://meet.example.org/a');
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

    public function test_the_input_names_only_the_facts_of_a_session(): void
    {
        $this->assertTrue((new SessionInput(['note', 'guestLimit']))->has('guestLimit'));
        $this->expectException(\InvalidArgumentException::class);

        // How a person comes is its program's, as its title is.
        new SessionInput(['registration']);
    }
}
