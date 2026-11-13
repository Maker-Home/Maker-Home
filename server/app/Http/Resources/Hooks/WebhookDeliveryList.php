<?php

declare(strict_types=1);

namespace App\Http\Resources\Hooks;

/**
 * One page of the delivery log of outgoing webhooks (docs/design.md INT-8, API-5).
 */
final readonly class WebhookDeliveryList
{
    /**
     * @param  list<WebhookDelivery>  $items  The deliveries, the newest first, each without what was sent.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
