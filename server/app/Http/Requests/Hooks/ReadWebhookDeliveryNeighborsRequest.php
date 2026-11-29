<?php

declare(strict_types=1);

namespace App\Http\Requests\Hooks;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of a delivery's place in the delivery log of outgoing webhooks (docs/design.md ADM-1, INT-8): the
 * log's own filters, each optional, as {@see WebhookDeliveryListFields} reads them for the log, and no page.
 */
#[Describes('Only deliveries on this subscription.', field: 'webhookSubscriptionId')]
#[Describes('Only deliveries in this state.', field: 'state')]
#[Describes('Only deliveries of this hook.', field: 'hookName')]
#[Filter('webhookSubscriptionId')]
#[Filter('state')]
#[Filter('hookName')]
final class ReadWebhookDeliveryNeighborsRequest extends ApiRequest
{
    use WebhookDeliveryListFields;

    /**
     * The log's filters.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->listRules();
    }
}
