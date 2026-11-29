<?php

declare(strict_types=1);

namespace App\Http\Requests\Hooks;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of reading the log of incoming webhooks (docs/design.md OPS-13, INT-9): one plugin's calls,
 * or the calls in one state, as {@see IncomingWebhookListFields} reads them, a page at a time.
 */
#[Describes('Only calls to this plugin.', field: 'pluginId')]
#[Describes('Only calls in this state.', field: 'state')]
#[Filter('pluginId')]
#[Filter('state')]
final class ListIncomingWebhooksRequest extends ApiRequest
{
    use IncomingWebhookListFields;
    use PagedRequest;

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
