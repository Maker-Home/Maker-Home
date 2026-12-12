<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Contracts\Billing\RenewalHold;
use App\Enums\Ledger\RenewalHoldReason;
use App\Models\Memberships\Membership;

/**
 * A membership's renewal held while a subscription its payment company runs itself still pays for it
 * (docs/design.md PAY-52, PAY-59, MIG-14), registered under {@see RenewalHoldReason::LegacySubscription}: the
 * mark is the subscription itself, one that names the membership and has not ended, and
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
     * Why each membership is not renewed by itself: a subscription at the payment company still pays for
     * it, read for them all in one statement.
     *
     * @param  list<array{membership: Membership, onDay: string}>  $asked  Each membership and its day, unread.
     * @return array<int, string> The reason, in words for an admin, by the position of what was asked; one no such subscription pays for is left out.
     */
    #[\Override]
    public function getReasons(array $asked): array
    {
        $held = array_flip($this->subscriptions->heldAmong(array_values(array_unique(array_map(static fn (array $one): int => $one['membership']->id, $asked)))));
        $reasons = [];
        foreach ($asked as $position => $one) {
            if (isset($held[$one['membership']->id])) {
                $reasons[$position] = 'Renewal is held: a subscription at the payment company still pays for it.';
            }
        }

        return $reasons;
    }
}
