<?php

declare(strict_types=1);

namespace Tests\Unit\Items;

use App\Enums\Items\RecurringItemState;
use App\Support\Items\RecurringItemDetails;
use App\Support\Memberships\MembershipDetails;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The one rule of where a holding of an extra item stands (docs/design.md SVC-4, SVC-8): active while
 * paid or not yet paid, in grace for its item's grace, expired after it, and ended once undone, found
 * empty, or asked to end and past what was paid; the day it next falls due; and the day its unit is to be
 * cleared by (SVC-15).
 */
final class RecurringItemDetailsTest extends TestCase
{
    /**
     * A day counted from a last paid day, which is today.
     *
     * @param  int  $days  How many days on; a negative count goes back.
     */
    private function day(int $days): string
    {
        return MembershipDetails::addDays(CarbonImmutable::now()->format('Y-m-d'), $days);
    }

    public function test_a_holding_is_active_while_paid_then_in_grace_then_expired(): void
    {
        $details = new RecurringItemDetails(false, false, false, $this->day(0), 14);

        $this->assertSame(RecurringItemState::Active, $details->stateOn($this->day(0)));
        $this->assertSame(RecurringItemState::Grace, $details->stateOn($this->day(1)));
        $this->assertSame(RecurringItemState::Grace, $details->stateOn($this->day(14)));
        $this->assertSame(RecurringItemState::Expired, $details->stateOn($this->day(15)));
        $this->assertSame($this->day(1), $details->nextDueOn());
    }

    public function test_a_holding_is_renewable_in_grace_or_expired_with_no_line_open_and_never_once_ended(): void
    {
        $details = new RecurringItemDetails(false, false, false, $this->day(0), 14);

        $this->assertFalse($details->renewableOn($this->day(0), false), 'Not while it is active.');
        $this->assertTrue($details->renewableOn($this->day(1), false));
        $this->assertTrue($details->renewableOn($this->day(15), false));
        $this->assertFalse($details->renewableOn($this->day(1), true), 'Not while a line is open.');
        foreach ([new RecurringItemDetails(true, false, false, $this->day(0), 14), new RecurringItemDetails(false, true, false, $this->day(0), 14), new RecurringItemDetails(false, false, true, $this->day(0), 14)] as $ended) {
            $this->assertFalse($ended->renewableOn($this->day(15), false), 'Not once undone, asked to end or its unit found empty.');
        }
        $this->assertFalse((new RecurringItemDetails(false, false, false, $this->day(0), 14, true))->renewableOn($this->day(1), false), 'A donation is never renewed.');
    }

    public function test_a_holding_with_no_grace_expires_the_day_after_its_last_paid_day(): void
    {
        $details = new RecurringItemDetails(false, false, false, $this->day(0), 0);

        $this->assertSame(RecurringItemState::Expired, $details->stateOn($this->day(1)));
    }

    public function test_a_holding_not_yet_paid_is_active_unless_asked_to_end(): void
    {
        $this->assertSame(RecurringItemState::Active, (new RecurringItemDetails(false, false, false, null, 14))->stateOn($this->day(-100)));
        $this->assertSame(RecurringItemState::Ended, (new RecurringItemDetails(false, true, false, null, 14))->stateOn($this->day(-100)));
        $this->assertNull((new RecurringItemDetails(false, false, false, null, 14))->nextDueOn());
    }

    public function test_a_holding_asked_to_end_runs_to_the_end_of_what_is_paid_and_renews_no_more(): void
    {
        $details = new RecurringItemDetails(false, true, false, $this->day(0), 14);

        $this->assertSame(RecurringItemState::Active, $details->stateOn($this->day(0)));
        $this->assertSame(RecurringItemState::Ended, $details->stateOn($this->day(1)));
        $this->assertNull($details->nextDueOn());
    }

    public function test_a_take_undone_or_a_unit_found_empty_has_ended_whatever_was_paid(): void
    {
        foreach ([new RecurringItemDetails(true, false, false, $this->day(0), 14), new RecurringItemDetails(false, false, true, $this->day(0), 14)] as $details) {
            $this->assertSame(RecurringItemState::Ended, $details->stateOn($this->day(-29)));
            $this->assertNull($details->nextDueOn());
        }
    }

    public function test_a_unit_is_to_be_cleared_its_days_to_clear_after_the_first_day_its_holding_stands_expired_or_ended(): void
    {
        $expired = new RecurringItemDetails(false, false, false, $this->day(0), 14, clearDays: 30);
        $asked = new RecurringItemDetails(false, true, false, $this->day(0), 14, clearDays: 30, endingAskedOn: $this->day(-40));
        $neverPaid = new RecurringItemDetails(false, true, false, null, 14, clearDays: 30, endingAskedOn: $this->day(3));

        $this->assertNull($expired->clearBy($this->day(14)), 'Not while it is in grace.');
        $this->assertSame([$this->day(15), $this->day(45)], [$expired->endedOn($this->day(15)), $expired->clearBy($this->day(15))], 'The day after its grace ends.');
        $this->assertNull($asked->clearBy($this->day(0)), 'Not while it runs to the end of what is paid.');
        $this->assertSame($this->day(31), $asked->clearBy($this->day(1)), 'The day after its last paid day.');
        $this->assertSame($this->day(33), $neverPaid->clearBy($this->day(5)), 'The day ending was asked, where nothing was paid.');
        $askedInGrace = new RecurringItemDetails(false, true, false, $this->day(0), 14, clearDays: 3, endingAskedOn: $this->day(10));
        $this->assertSame([$this->day(10), $this->day(13)], [$askedInGrace->endedOn($this->day(10)), $askedInGrace->clearBy($this->day(10))], 'Asked in grace, it is to be cleared from the day it was asked, never from a day gone.');
        $this->assertNull((new RecurringItemDetails(false, false, true, $this->day(0), 14, clearDays: 30))->clearBy($this->day(60)), 'None once its unit was confirmed empty.');
        $this->assertNull((new RecurringItemDetails(true, false, false, $this->day(0), 14, clearDays: 30))->clearBy($this->day(60)), 'None once its take was undone.');
    }
}
