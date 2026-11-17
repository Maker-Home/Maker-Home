<?php

declare(strict_types=1);

namespace App\Support\LegacySubscriptions;

use App\Enums\LegacySubscriptions\LegacySubscriptionLinkedBy;
use App\Enums\LegacySubscriptions\LegacySubscriptionStatus;

/**
 * What the list of legacy subscriptions is kept to (docs/design.md PAY-53, PAY-58): each a filter, null for
 * none.
 */
final readonly class LegacySubscriptionFilter
{
    /**
     * @param  ?string  $personId  Only the subscriptions that pay for this person, by their public id.
     * @param  ?LegacySubscriptionStatus  $status  Only those that stand so.
     * @param  ?LegacySubscriptionLinkedBy  $linkedBy  Only those linked so.
     * @param  ?bool  $paymentLate  Only those whose payment is late, or only those whose payment is not.
     */
    public function __construct(
        public ?string $personId = null,
        public ?LegacySubscriptionStatus $status = null,
        public ?LegacySubscriptionLinkedBy $linkedBy = null,
        public ?bool $paymentLate = null,
    ) {}
}
