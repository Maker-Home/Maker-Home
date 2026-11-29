<?php

declare(strict_types=1);

namespace App\Http\Requests\Hooks;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of an outgoing webhook subscription's place in the list of subscriptions (docs/design.md ADM-1,
 * INT-8): the list's own filter, optional, as {@see WebhookSubscriptionListFields} reads it for the list,
 * and no page.
 */
#[Describes('Only subscriptions that do, or do not, carry personal data.', field: 'carriesPersonalData')]
#[Filter('carriesPersonalData')]
final class ReadWebhookSubscriptionNeighborsRequest extends ApiRequest
{
    use WebhookSubscriptionListFields;

    /**
     * The list's filter.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->listRules();
    }
}
