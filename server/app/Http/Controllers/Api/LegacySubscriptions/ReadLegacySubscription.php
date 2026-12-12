<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\LegacySubscriptions;

use App\Http\Resources\LegacySubscriptions\LegacySubscription as LegacySubscriptionResource;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Services\LegacySubscriptions\LegacySubscriptionResources;
use Illuminate\Http\Request;

/**
 * Read a subscription that a payment company runs itself for a membership (docs/design.md PAY-53, PAY-58,
 * PAY-59): the admin's page of the subscription reads it when it opens, and the member's Billing page reads
 * the one their move is about. It answers what the company reports of it, whether its payment is late,
 * how a payer cancels it at the company, and where the member's move to a saved method stands, in its
 * three steps, each a day once it is done and worked out when it is read. The member reads their own, and
 * the payer and the adults on their household's account read it too.
 */
final readonly class ReadLegacySubscription
{
    /**
     * @param  LegacySubscriptionResources  $resources  The subscription as it stands.
     */
    public function __construct(private LegacySubscriptionResources $resources) {}

    /**
     * The subscription.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  LegacySubscription  $legacySubscriptionId  The subscription the path named.
     */
    public function __invoke(Request $request, LegacySubscription $legacySubscriptionId): LegacySubscriptionResource
    {
        return $this->resources->of($legacySubscriptionId);
    }
}
