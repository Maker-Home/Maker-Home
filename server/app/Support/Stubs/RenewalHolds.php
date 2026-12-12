<?php

declare(strict_types=1);

namespace App\Support\Stubs;

use App\Contracts\Billing\RenewalHold;
use App\Enums\Ledger\RenewalHoldReason;
use App\Models\Memberships\Membership;

/**
 * The reasons the billing schedule does not renew a membership by itself (docs/design.md PAY-33, PAY-59):
 * the part that owns a reason registers its {@see RenewalHold} here once, under its case of
 * {@see RenewalHoldReason}, from its own service provider's `boot()`, and the schedule asks every one. A
 * membership is held while any reason holds. What must be held is the enum, so a reason no part has
 * registered is known and named, where an empty list would only say that none is.
 *
 * A part registers a closure that makes its hold, so nothing it depends on is built at boot in every
 * process: the hold is made the first time the schedule asks, and once.
 */
final class RenewalHolds
{
    /** @var array<string, \Closure(): RenewalHold> What makes each hold, by its reason's value. */
    private array $makers = [];

    /** @var array<string, RenewalHold> Each hold made so far, by its reason's value. */
    private array $made = [];

    /**
     * Register a hold.
     *
     * @param  RenewalHoldReason  $reason  The reason it holds a membership for, which its part owns.
     * @param  \Closure(): RenewalHold  $make  What makes the hold, called the first time it is asked.
     *
     * @throws \LogicException When a hold for that reason is registered already.
     */
    public function add(RenewalHoldReason $reason, \Closure $make): void
    {
        if (isset($this->makers[$reason->value])) {
            throw new \LogicException("The renewal hold for {$reason->value} is registered twice.");
        }
        $this->makers[$reason->value] = $make;
    }

    /**
     * The reasons a hold is registered for, in the order they were registered.
     *
     * @return list<RenewalHoldReason>
     */
    public function reasons(): array
    {
        return array_map(static fn (string $reason): RenewalHoldReason => RenewalHoldReason::from($reason), array_keys($this->makers));
    }

    /**
     * Why a membership is not renewed by itself on a day: every reason that holds, in the order the holds
     * were registered.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $onDay  The day, `Y-m-d` in the organization's time zone.
     * @return list<string> Empty where nothing holds it.
     */
    public function reasonsFor(Membership $membership, string $onDay): array
    {
        return array_values($this->holding([['membership' => $membership, 'onDay' => $onDay]])[0]);
    }

    /**
     * Which reasons hold a membership on a day, in the order the holds were registered.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $onDay  The day, `Y-m-d` in the organization's time zone.
     * @return list<RenewalHoldReason> Empty where nothing holds it.
     */
    public function heldFor(Membership $membership, string $onDay): array
    {
        return self::reasonsOf($this->holding([['membership' => $membership, 'onDay' => $onDay]])[0]);
    }

    /**
     * Why each of some memberships is not renewed by itself on the day it is asked about, as
     * {@see reasonsFor()} answers one: each hold asked once for them all.
     *
     * @param  list<array{membership: Membership, onDay: string}>  $asked  Each membership and its day, `Y-m-d` in the organization's time zone.
     * @return list<list<string>> In the order asked; empty where nothing holds it.
     */
    public function reasonsAmong(array $asked): array
    {
        return array_map(array_values(...), $this->holding($asked));
    }

    /**
     * Which reasons hold each of some memberships on the day it is asked about, as {@see heldFor()} answers
     * one: each hold asked once for them all.
     *
     * @param  list<array{membership: Membership, onDay: string}>  $asked  Each membership and its day, `Y-m-d` in the organization's time zone.
     * @return list<list<RenewalHoldReason>> In the order asked; empty where nothing holds it.
     */
    public function heldAmong(array $asked): array
    {
        return array_map(self::reasonsOf(...), $this->holding($asked));
    }

    /**
     * Each reason that holds each membership asked about on its day, with its words, every hold asked once.
     *
     * @param  list<array{membership: Membership, onDay: string}>  $asked  Each membership and its day.
     * @return list<array<string, string>> The words, by the reason's value, in the order asked.
     */
    private function holding(array $asked): array
    {
        if ($asked === []) {
            return [];
        }
        $reasons = array_fill(0, count($asked), []);
        foreach ($this->makers as $key => $make) {
            foreach (($this->made[$key] ??= $make())->getReasons($asked) as $position => $reason) {
                $reasons[$position][$key] = $reason;
            }
        }

        return $reasons;
    }

    /**
     * The reasons of a membership's words by reason.
     *
     * @param  array<string, string>  $holding  The words, by the reason's value.
     * @return list<RenewalHoldReason>
     */
    private static function reasonsOf(array $holding): array
    {
        return array_map(static fn (string $reason): RenewalHoldReason => RenewalHoldReason::from($reason), array_keys($holding));
    }
}
