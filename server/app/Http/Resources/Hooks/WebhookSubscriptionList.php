<?php

declare(strict_types=1);

namespace App\Http\Resources\Hooks;

/**
 * One page of the outgoing webhook subscriptions (docs/design.md INT-8, API-5).
 */
final readonly class WebhookSubscriptionList
{
    /**
     * @param  list<WebhookSubscription>  $items  The subscriptions, the newest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
