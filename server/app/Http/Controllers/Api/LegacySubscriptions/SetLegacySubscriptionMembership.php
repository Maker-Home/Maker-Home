<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\LegacySubscriptions;

use App\Http\Requests\LegacySubscriptions\SetLegacySubscriptionMembershipRequest;
use App\Http\Resources\LegacySubscriptions\LegacySubscription as LegacySubscriptionAnswer;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Services\LegacySubscriptions\LegacySubscriptionChanges;
use App\Services\LegacySubscriptions\LegacySubscriptionResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Link a subscription that a payment company runs itself to another membership (docs/design.md PAY-53,
 * PAY-55): the subscription's page sets it where it was linked to the wrong member, or the member's
 * membership changed. Its payments pay that membership from then on, and it holds that membership's
 * renewal while it is active; it is linked by an admin. One that names the membership already is answered
 * as it is.
 */
final readonly class SetLegacySubscriptionMembership
{
    /**
     * @param  LegacySubscriptionChanges  $changes  Links it.
     * @param  LegacySubscriptionResources  $answers  It as it stands.
     */
    public function __construct(
        private LegacySubscriptionChanges $changes,
        private LegacySubscriptionResources $answers,
    ) {}

    /**
     * Link it.
     *
     * @param  SetLegacySubscriptionMembershipRequest  $request  The membership.
     * @param  LegacySubscription  $legacySubscriptionId  The subscription the path named.
     * @return LegacySubscriptionAnswer|Refusal A refusal with code `unknownReference` for a membership that
     *                                          is not one there is; `membershipEnded` for one that has
     *                                          ended; `unavailable` while a report of it is being taken.
     */
    public function __invoke(SetLegacySubscriptionMembershipRequest $request, LegacySubscription $legacySubscriptionId): LegacySubscriptionAnswer|Refusal
    {
        $linked = $this->changes->setMembership($legacySubscriptionId, $request->membershipId(), Caller::of($request));

        return $linked instanceof Refusal ? $linked : $this->answers->of($linked);
    }
}
