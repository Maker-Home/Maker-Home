<?php

declare(strict_types=1);

namespace App\Http\Requests\Hooks;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of reading the delivery log of outgoing webhooks (docs/design.md INT-8, ADM-5): only one
 * subscription's, one state's or one hook's deliveries, each if wanted, as {@see WebhookDeliveryListFields}
 * reads them, and the page.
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
    use WebhookDeliveryListFields;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...$this->listRules(), ...$this->pageRules()];
    }
}
