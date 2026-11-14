<?php

declare(strict_types=1);

namespace App\Support\Seams;

use App\Contracts\Billing\RenewalHold;
use App\Models\Memberships\Membership;

/**
 * The reasons the billing schedule does not renew a membership by itself (docs/design.md PAY-33, PAY-59):
 * each part with such a reason registers its {@see RenewalHold} here once, from its own service provider's
 * `boot()`, and the schedule asks every one. A membership is held while any reason holds.
 *
 * A part registers a closure that makes its hold, so nothing it depends on is built at boot in every
 * process: the hold is made the first time the schedule asks, and once.
 */
final class RenewalHolds
{
    /** @var array<string, \Closure(): RenewalHold> What makes each hold, by the hold's name. */
    private array $makers = [];

    /** @var array<string, RenewalHold> Each hold made so far, by its name. */
    private array $made = [];

    /**
     * Register a hold.
     *
     * @param  string  $name  The hold's name, for the message that refuses a second one: its part's.
     * @param  \Closure(): RenewalHold  $make  What makes the hold, called the first time it is asked.
     *
     * @throws \LogicException When a hold of that name is registered already.
     */
    public function add(string $name, \Closure $make): void
    {
        if (isset($this->makers[$name])) {
            throw new \LogicException("The renewal hold {$name} is registered twice.");
        }
        $this->makers[$name] = $make;
    }

    /**
     * The names of the holds registered, in the order they were registered.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->makers);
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
        $reasons = [];
        foreach ($this->makers as $name => $make) {
            $reason = ($this->made[$name] ??= $make())->reason($membership, $onDay);
            if ($reason !== null) {
                $reasons[] = $reason;
            }
        }

        return $reasons;
    }
}
