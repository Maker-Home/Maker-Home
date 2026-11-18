<?php

declare(strict_types=1);

namespace App\Http\Requests\Hooks;

use App\Enums\Catalogue\HookName;
use App\Enums\Hooks\WebhookDeliveryState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Hooks\WebhookDeliveryFilter;
use Illuminate\Validation\Rule;

/**
 * The input of reading the delivery log of outgoing webhooks (docs/design.md INT-8, ADM-5): only one
 * subscription's, one state's or one hook's deliveries, each if wanted, and the page.
 */
#[Describes('Only deliveries on this subscription.', field: 'webhookSubscriptionId')]
#[Describes('Only deliveries in this state.', field: 'state')]
#[Describes('Only deliveries of this hook.', field: 'hookName')]
#[Filter('webhookSubscriptionId')]
#[Filter('state')]
#[Filter('hookName')]
final class ListWebhookDeliveriesRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'webhookSubscriptionId' => ['sometimes', 'string', 'regex:/^[A-Za-z0-9]{22,64}$/'],
            'state' => ['sometimes', Rule::enum(WebhookDeliveryState::class)],
            'hookName' => ['sometimes', Rule::enum(HookName::class)],
            ...$this->pageRules(),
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
