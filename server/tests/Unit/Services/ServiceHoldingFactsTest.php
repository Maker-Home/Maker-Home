<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Enums\Services\ServiceHoldingState;
use App\Support\Memberships\MembershipFacts;
use App\Support\Services\ServiceHoldingFacts;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The one rule of where a holding of an extra service stands (docs/design.md SVC-4, SVC-8): active while
 * paid or not yet paid, in grace for its service's grace, expired after it, and ended once undone, found
 * empty, or asked to end and past what was paid; and the day it next falls due.
 */
final class ServiceHoldingFactsTest extends TestCase
{
    /**
     * A day counted from a last paid day, which is today.
     *
     * @param  int  $days  How many days on; a negative count goes back.
     */
    private function day(int $days): string
    {
        return MembershipFacts::addDays(CarbonImmutable::now()->format('Y-m-d'), $days);
    }

    public function test_a_holding_is_active_while_paid_then_in_grace_then_expired(): void
    {
        $facts = new ServiceHoldingFacts(false, false, false, $this->day(0), 14);

        $this->assertSame(ServiceHoldingState::Active, $facts->stateOn($this->day(0)));
        $this->assertSame(ServiceHoldingState::Grace, $facts->stateOn($this->day(1)));
        $this->assertSame(ServiceHoldingState::Grace, $facts->stateOn($this->day(14)));
        $this->assertSame(ServiceHoldingState::Expired, $facts->stateOn($this->day(15)));
        $this->assertSame($this->day(1), $facts->nextDueOn());
    }

    public function test_a_holding_with_no_grace_expires_the_day_after_its_last_paid_day(): void
    {
        $facts = new ServiceHoldingFacts(false, false, false, $this->day(0), 0);

        $this->assertSame(ServiceHoldingState::Expired, $facts->stateOn($this->day(1)));
    }

    public function test_a_holding_not_yet_paid_is_active_unless_asked_to_end(): void
    {
        $this->assertSame(ServiceHoldingState::Active, (new ServiceHoldingFacts(false, false, false, null, 14))->stateOn($this->day(-100)));
        $this->assertSame(ServiceHoldingState::Ended, (new ServiceHoldingFacts(false, true, false, null, 14))->stateOn($this->day(-100)));
        $this->assertNull((new ServiceHoldingFacts(false, false, false, null, 14))->nextDueOn());
    }

    public function test_a_holding_asked_to_end_runs_to_the_end_of_what_is_paid_and_renews_no_more(): void
    {
        $facts = new ServiceHoldingFacts(false, true, false, $this->day(0), 14);

        $this->assertSame(ServiceHoldingState::Active, $facts->stateOn($this->day(0)));
        $this->assertSame(ServiceHoldingState::Ended, $facts->stateOn($this->day(1)));
        $this->assertNull($facts->nextDueOn());
    }

    public function test_a_take_undone_or_a_unit_found_empty_has_ended_whatever_was_paid(): void
    {
        foreach ([new ServiceHoldingFacts(true, false, false, $this->day(0), 14), new ServiceHoldingFacts(false, false, true, $this->day(0), 14)] as $facts) {
            $this->assertSame(ServiceHoldingState::Ended, $facts->stateOn($this->day(-29)));
            $this->assertNull($facts->nextDueOn());
        }
    }
}
