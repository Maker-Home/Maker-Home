<?php

declare(strict_types=1);

namespace App\Http\Requests\Hooks;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the outgoing webhook subscriptions (docs/design.md INT-8, PRM-8): only those that
 * do, or do not, carry personal data, if wanted, as {@see WebhookSubscriptionListFields} reads it, and the
 * page.
 */
#[Describes('Only subscriptions that do, or do not, carry personal data.', field: 'carriesPersonalData')]
#[Filter('carriesPersonalData')]
final class ListWebhookSubscriptionsRequest extends ApiRequest
{
    use PagedRequest;
    use WebhookSubscriptionListFields;

    /**
     * The filter, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...$this->listRules(), ...$this->pageRules()];
    }
}
