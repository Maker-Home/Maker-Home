<?php

declare(strict_types=1);

namespace App\Support\Hooks;

use App\Enums\Catalogue\HookName;
use App\Enums\Hooks\WebhookDeliveryState;

/**
 * Which deliveries of outgoing webhooks a list asks for (docs/design.md INT-8, ADM-5): each filter
 * optional.
 */
final readonly class WebhookDeliveryFilter
{
    /**
     * @param  ?string  $subscriptionId  Only deliveries on the subscription of this public id.
     * @param  ?WebhookDeliveryState  $state  Only deliveries in this state.
     * @param  ?HookName  $hookName  Only deliveries of this hook.
     */
    public function __construct(
        public ?string $subscriptionId = null,
        public ?WebhookDeliveryState $state = null,
        public ?HookName $hookName = null,
    ) {}
}
