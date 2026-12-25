<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\Item;
use App\ApiClient\ItemPrice;
use App\ApiClient\ItemTakenBy;
use App\ApiClient\ItemUnit;
use App\ApiClient\RecurringItem;
use App\ApiClient\RecurringItemState;
use App\Enums\Tone;
use App\Support\Admin\ItemWords;
use App\Support\Admin\MembershipWords;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ItemAnswers as S;

/**
 * An item's words for its prices, choices, states and units, with free units counted only for an item with numbered
 * units and what comes next following where a holding stands.
 */
final class ItemWordsTest extends TestCase
{
    public function test_the_prices_read_as_money_is_written_and_a_term_taken_off_is_left_out(): void
    {
        $terms = [ItemPrice::fromArray(S::term('m', 'monthly', 500)), ItemPrice::fromArray(S::term('y', 'yearly', 5000, false))];

        $this->assertSame('$5.00 a month', ItemWords::prices($terms));
        $this->assertSame('$5.00 a month, or $50.00 a year', ItemWords::prices($terms, false));
        $this->assertSame('No price', ItemWords::prices([]));
    }

    public function test_every_choice_and_state_has_words_and_a_newer_one_is_read_as_words(): void
    {
        foreach (ItemTakenBy::cases() as $takenBy) {
            $this->assertNotSame($takenBy->value, ItemWords::takenBy($takenBy));
        }
        foreach (RecurringItemState::cases() as $state) {
            $this->assertDoesNotMatchRegularExpression('/^[a-z]/', ItemWords::state($state), 'No raw value: '.$state->value);
        }
        $this->assertSame('Payment late', ItemWords::state(RecurringItemState::Grace));
        $this->assertSame('On hold', ItemWords::state('onHold'));
        $this->assertSame(Tone::Danger, ItemWords::stateTone(RecurringItemState::Expired));
    }

    public function test_free_units_are_counted_only_for_an_item_with_numbered_units(): void
    {
        $tote = Item::fromArray(S::item('tote', 'Storage bin'));
        $full = Item::fromArray(S::item('full', 'Full', ['freeUnits' => 0]));
        $plain = Item::fromArray(S::item('plain', 'Plain', ['numbered' => false, 'units' => null, 'freeUnits' => null]));

        $this->assertSame('3 of 10 free', ItemWords::freeUnits($tote));
        $this->assertNull(ItemWords::freeUnits($plain));
        $this->assertFalse(ItemWords::noneFree($tote));
        $this->assertTrue(ItemWords::noneFree($full));
        $this->assertFalse(ItemWords::noneFree($plain));
    }

    public function test_a_unit_reads_as_its_number_and_place_and_its_state_in_its_words_and_tone(): void
    {
        $this->assertSame('14, Rack B', ItemWords::unit(ItemUnit::fromArray(S::unit('u', 't'))));
        $read = [];
        foreach (['paid', 'overdue', 'toClear', 'offered', 'free', 'outOfUse'] as $state) {
            $unit = ItemUnit::fromArray(S::unit('u', 't', ['state' => $state]));
            $read[] = [ItemWords::unitState($unit), ItemWords::unitStateTone($unit)->value];
        }
        $this->assertSame([['Paid', 'success'], ['Overdue', 'warning'], ['To clear', 'danger'], ['Offered', 'info'], ['Free', 'neutral'], ['Out of use', 'neutral']], $read);
    }

    public function test_what_comes_next_and_what_may_be_done_follow_where_a_holding_stands(): void
    {
        $running = RecurringItem::fromArray(S::holding('h', 'p', 'Sample Member'));
        $ending = RecurringItem::fromArray(S::holding('h', 'p', 'Sample Member', ['endingAskedAt' => A::MOMENT, 'nextDueOn' => null]));
        $first = RecurringItem::fromArray(S::holding('h', 'p', 'Sample Member', ['paidThrough' => null, 'nextDueOn' => null]));
        $expired = RecurringItem::fromArray(S::holding('h', 'p', 'Sample Member', ['state' => 'expired', 'nextDueOn' => null]));
        $emptied = RecurringItem::fromArray(S::holding('h', 'p', 'Sample Member', ['state' => 'ended', 'nextDueOn' => null, 'unitReleasedAt' => A::MOMENT]));

        $this->assertSame('Next charged on '.MembershipWords::day(S::day('+17 days')), ItemWords::next($running));
        $this->assertSame('Ends after '.MembershipWords::day(S::day('+16 days')), ItemWords::next($ending));
        $this->assertSame('Its first payment is being made', ItemWords::next($first));
        $this->assertSame('Not charged again', ItemWords::next($expired));
        $this->assertTrue(ItemWords::mayEnd($running));
        $this->assertFalse(ItemWords::mayEnd($ending));
        $this->assertFalse(ItemWords::mayEnd($expired));
        $this->assertFalse(ItemWords::waitsToBeEmptied($running));
        $this->assertTrue(ItemWords::waitsToBeEmptied($expired));
        $this->assertFalse(ItemWords::waitsToBeEmptied($emptied));
    }
}
