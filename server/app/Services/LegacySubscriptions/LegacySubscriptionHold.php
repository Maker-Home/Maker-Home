<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Contracts\Billing\RenewalHold;
use App\Enums\Ledger\RenewalHoldReason;
use App\Models\Memberships\Membership;

/**
 * A membership's renewal held while a subscription its payment company runs itself still pays for it
 * (docs/design.md PAY-52, PAY-59, MIG-14), registered under {@see RenewalHoldReason::LegacySubscription}: the
 * mark is the subscription itself, one that names the membership and is neither moved nor ended, and
 * nothing is stored on the membership (P6). So the schedule raises no invoice and orders no charge for it,
 * whatever method its payer has saved. It reads and writes nothing else.
 */
final readonly class LegacySubscriptionHold implements RenewalHold
{
    /**
     * @param  LegacySubscriptions  $subscriptions  The subscription that holds a membership.
     */
    public function __construct(private LegacySubscriptions $subscriptions) {}

    /**
     * Why the membership is not renewed by itself: a subscription at the payment company still pays for it.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $onDay  The day, `Y-m-d` in the organization's time zone.
     * @return ?string The reason, in words for an admin; null where no such subscription pays for it.
     */
    #[\Override]
    public function reason(Membership $membership, string $onDay): ?string
    {
        return $this->subscriptions->holding($membership) === null ? null : 'Renewal is held: a subscription at the payment company still pays for it.';
    }
}
