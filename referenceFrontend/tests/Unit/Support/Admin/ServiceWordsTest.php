<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\Service;
use App\ApiClient\ServiceHolding;
use App\ApiClient\ServiceHoldingState;
use App\ApiClient\ServiceTakenBy;
use App\ApiClient\ServiceTerm;
use App\ApiClient\ServiceUnit;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\ServiceWords;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ServiceAnswers as S;

final class ServiceWordsTest extends TestCase
{
    public function test_the_prices_read_as_money_is_written_and_a_term_taken_off_is_left_out(): void
    {
        $terms = [ServiceTerm::fromArray(S::term('m', 'monthly', 500)), ServiceTerm::fromArray(S::term('y', 'yearly', 5000, false))];

        $this->assertSame('$5.00 a month', ServiceWords::prices($terms));
        $this->assertSame('$5.00 a month, or $50.00 a year', ServiceWords::prices($terms, false));
        $this->assertSame('No price', ServiceWords::prices([]));
    }

    public function test_every_choice_and_state_has_words_and_a_newer_one_is_read_as_words(): void
    {
        foreach (ServiceTakenBy::cases() as $takenBy) {
            $this->assertNotSame($takenBy->value, ServiceWords::takenBy($takenBy));
        }
        foreach (ServiceHoldingState::cases() as $state) {
            $this->assertDoesNotMatchRegularExpression('/^[a-z]/', ServiceWords::state($state), 'No raw value: '.$state->value);
        }
        $this->assertSame('Payment late', ServiceWords::state(ServiceHoldingState::Grace));
        $this->assertSame('On hold', ServiceWords::state('onHold'));
        $this->assertSame('bg-danger-lt', ServiceWords::stateBadge(ServiceHoldingState::Expired));
    }

    public function test_free_units_are_counted_only_for_a_service_with_numbered_units(): void
    {
        $tote = Service::fromArray(S::service('tote', 'Storage tote'));
        $full = Service::fromArray(S::service('full', 'Full', ['freeUnits' => 0]));
        $plain = Service::fromArray(S::service('plain', 'Plain', ['numbered' => false, 'units' => null, 'freeUnits' => null]));

        $this->assertSame('3 of 10 free', ServiceWords::freeUnits($tote));
        $this->assertNull(ServiceWords::freeUnits($plain));
        $this->assertFalse(ServiceWords::noneFree($tote));
        $this->assertTrue(ServiceWords::noneFree($full));
        $this->assertFalse(ServiceWords::noneFree($plain));
    }

    public function test_a_unit_reads_as_its_number_and_place_and_is_free_held_or_retired(): void
    {
        $this->assertSame('14, Rack B', ServiceWords::unit(ServiceUnit::fromArray(S::unit('u', 't'))));
        $this->assertSame('Free', ServiceWords::unitState(ServiceUnit::fromArray(S::unit('u', 't'))));
        $this->assertSame('Held', ServiceWords::unitState(ServiceUnit::fromArray(S::unit('u', 't', ['held' => true]))));
        $this->assertSame('Deleted', ServiceWords::unitState(ServiceUnit::fromArray(S::unit('u', 't', ['held' => true, 'retiredAt' => A::MOMENT]))));
    }

    public function test_what_comes_next_and_what_may_be_done_follow_where_a_holding_stands(): void
    {
        $running = ServiceHolding::fromArray(S::holding('h', 'p', 'Sample Member'));
        $ending = ServiceHolding::fromArray(S::holding('h', 'p', 'Sample Member', ['endingAskedAt' => A::MOMENT, 'nextDueOn' => null]));
        $first = ServiceHolding::fromArray(S::holding('h', 'p', 'Sample Member', ['paidThrough' => null, 'nextDueOn' => null]));
        $expired = ServiceHolding::fromArray(S::holding('h', 'p', 'Sample Member', ['state' => 'expired', 'nextDueOn' => null]));
        $emptied = ServiceHolding::fromArray(S::holding('h', 'p', 'Sample Member', ['state' => 'ended', 'nextDueOn' => null, 'unitReleasedAt' => A::MOMENT]));

        $this->assertSame('Next charged on '.MembershipWords::day(S::day('+17 days')), ServiceWords::next($running));
        $this->assertSame('Ends after '.MembershipWords::day(S::day('+16 days')), ServiceWords::next($ending));
        $this->assertSame('Its first payment is being made', ServiceWords::next($first));
        $this->assertSame('Not charged again', ServiceWords::next($expired));
        $this->assertTrue(ServiceWords::mayEnd($running));
        $this->assertFalse(ServiceWords::mayEnd($ending));
        $this->assertFalse(ServiceWords::mayEnd($expired));
        $this->assertFalse(ServiceWords::waitsToBeEmptied($running));
        $this->assertTrue(ServiceWords::waitsToBeEmptied($expired));
        $this->assertFalse(ServiceWords::waitsToBeEmptied($emptied));
    }
}
