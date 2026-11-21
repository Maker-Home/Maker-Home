<?php

declare(strict_types=1);

namespace App\Http\Resources\LegacySubscriptions;

/**
 * The legacy subscriptions on record set beside the ones the payment companies run themselves, as the API
 * gives it (docs/design.md MIG-35): one item for each payment plugin in use that reads its company's
 * subscription payments, in the order the plugins are installed, and none where no plugin does. It is
 * worked out when it is read, and nothing of it is stored (P6).
 */
final readonly class LegacySubscriptionComparison
{
    /**
     * @param  list<LegacySubscriptionComparisonItem>  $items  One for each payment plugin that reads its company's subscription payments.
     */
    public function __construct(
        public array $items,
    ) {}
}
