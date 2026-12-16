<?php

declare(strict_types=1);

namespace App\Http\Requests\Hooks;

use App\Enums\Catalogue\HookName;
use App\Enums\Hooks\WebhookDeliveryState;
use App\Support\Api\InputIdNames;
use App\Support\Hooks\WebhookDeliveryFilter;
use Illuminate\Validation\Rule;

/**
 * The fields that say which deliveries of outgoing webhooks the log keeps (docs/design.md INT-8, ADM-5,
 * ADM-1): only one subscription's, one state's or one hook's deliveries, each if wanted, as the log and a
 * delivery's place in it both read them.
 */
trait WebhookDeliveryListFields
{
    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'webhookSubscriptionId' => ['sometimes', 'string', 'regex:'.InputIdNames::ID_PATTERN],
            'state' => ['sometimes', Rule::enum(WebhookDeliveryState::class)],
            'hookName' => ['sometimes', Rule::enum(HookName::class)],
        ];
    }

    /**
     * The deliveries asked for.
     */
    public function filter(): WebhookDeliveryFilter
    {
        $subscriptionId = $this->validated('webhookSubscriptionId');
        $state = $this->validated('state');
        $hookName = $this->validated('hookName');

        return new WebhookDeliveryFilter(
            is_string($subscriptionId) ? $subscriptionId : null,
            is_string($state) ? WebhookDeliveryState::from($state) : null,
            is_string($hookName) ? HookName::from($hookName) : null,
        );
    }
}
