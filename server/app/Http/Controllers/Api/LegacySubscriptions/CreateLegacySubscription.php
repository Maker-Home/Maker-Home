<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\LegacySubscriptions;

use App\Http\Requests\LegacySubscriptions\CreateLegacySubscriptionRequest;
use App\Http\Resources\LegacySubscriptions\LegacySubscription;
use App\Services\LegacySubscriptions\LegacySubscriptionChanges;
use App\Services\LegacySubscriptions\LegacySubscriptionResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Make a subscription that a payment company runs itself by hand (docs/design.md PAY-53, PAY-55): the
 * treasurer's page of subscriptions makes one for a member whose subscription the import did not bring.
 * It names the payment plugin whose company runs it and the membership it pays for, and holds that
 * membership's renewal here from then on; the company's id for it, the payer's email address there, the
 * amount and the interval may be left out, and the first notice that matches its payer by email gives the
 * id. It is linked by an admin. A second press under the same key makes one.
 */
final readonly class CreateLegacySubscription
{
    /**
     * @param  LegacySubscriptionChanges  $changes  Makes it.
     * @param  LegacySubscriptionResources  $resources  It as it stands.
     */
    public function __construct(
        private LegacySubscriptionChanges $changes,
        private LegacySubscriptionResources $resources,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateLegacySubscriptionRequest  $request  What it is made with.
     * @return LegacySubscription|Refusal A refusal with code `unknownReference` for a plugin or a membership
     *                                    the body names that is not one there is; `membershipEnded` for a
     *                                    membership that has ended; `alreadyAssigned` where a subscription of
     *                                    that plugin has the company's id already; `unavailable` while a
     *                                    report of it is being taken.
     */
    public function __invoke(CreateLegacySubscriptionRequest $request): LegacySubscription|Refusal
    {
        $made = $this->changes->create($request->subscription(), Caller::of($request));

        return $made instanceof Refusal ? $made : $this->resources->of($made);
    }
}
