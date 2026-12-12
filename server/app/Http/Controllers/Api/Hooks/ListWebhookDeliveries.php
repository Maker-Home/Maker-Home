<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Http\Requests\Hooks\ListWebhookDeliveriesRequest;
use App\Http\Resources\Hooks\WebhookDelivery;
use App\Http\Resources\Hooks\WebhookDeliveryList;
use App\Services\Hooks\WebhookDeliveries;
use App\Support\Refusal;

/**
 * Read the delivery log of outgoing webhooks (docs/design.md INT-8, ADM-5, OPS-4): each delivery with its
 * tries and where it stands, the newest first, without what was sent, behind a recent reauthentication.
 * Deliveries are kept for as long as a setting keeps them.
 */
final readonly class ListWebhookDeliveries
{
    /**
     * @param  WebhookDeliveries  $deliveries  The delivery log.
     */
    public function __construct(private WebhookDeliveries $deliveries) {}

    /**
     * One page of the deliveries asked for.
     *
     * @param  ListWebhookDeliveriesRequest  $request  The filters and the page.
     * @return WebhookDeliveryList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListWebhookDeliveriesRequest $request): WebhookDeliveryList|Refusal
    {
        $page = $this->deliveries->page($request->filter(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new WebhookDeliveryList(array_map(WebhookDelivery::inList(...), $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
