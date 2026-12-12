<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentAbility;
use App\Support\Refusal;

/**
 * The call of {@see PaymentAbility::CancelsSubscriptions} (docs/design.md PAY-59, MIG-14): cancel, at
 * the payment company, a subscription it runs itself, so a member moved to a saved method here is not
 * charged by both. It acts.
 */
interface SubscriptionCancellation
{
    /**
     * Cancel a subscription. Canceling one already canceled is done already, and answers the same.
     *
     * @param  string  $subscriptionKey  The payment company's own id for the subscription.
     * @return true|Refusal A refusal with code `notFound` for a subscription it does not have;
     *                      `unavailable` when nothing was done.
     */
    public function cancelSubscription(string $subscriptionKey): true|Refusal;
}
