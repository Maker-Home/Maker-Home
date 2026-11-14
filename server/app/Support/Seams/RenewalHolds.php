<?php

declare(strict_types=1);

namespace App\Support\Seams;

use App\Contracts\Billing\RenewalHold;
use App\Models\Memberships\Membership;

/**
 * The reasons the billing schedule does not renew a membership by itself (docs/design.md PAY-33, PAY-59):
 * each part with such a reason registers its {@see RenewalHold} here once, from its own service provider's
 * `boot()`, and the schedule asks every one. A membership is held while any reason holds.
 */
final class RenewalHolds
{
    /** @var array<class-string<RenewalHold>, RenewalHold> By the hold's class. */
    private array $holds = [];

    /**
     * Register a hold.
     *
     * @param  RenewalHold  $hold  The hold.
     *
     * @throws \LogicException When a hold of its class is registered already.
     */
    public function add(RenewalHold $hold): void
    {
        if (isset($this->holds[$hold::class])) {
            throw new \LogicException('The renewal hold '.$hold::class.' is registered twice.');
        }
        $this->holds[$hold::class] = $hold;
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
        foreach ($this->holds as $hold) {
            $reason = $hold->reason($membership, $onDay);
            if ($reason !== null) {
                $reasons[] = $reason;
            }
        }

        return $reasons;
    }
}
