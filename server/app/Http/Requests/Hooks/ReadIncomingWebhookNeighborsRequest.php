<?php

declare(strict_types=1);

namespace App\Http\Requests\Hooks;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of an incoming webhook's place in the log of incoming webhooks (docs/design.md ADM-1, OPS-13):
 * the log's own filters, each optional, as {@see IncomingWebhookListFields} reads them for the log, and no
 * page.
 */
#[Describes('Only calls to this plugin.', field: 'pluginId')]
#[Describes('Only calls in this state.', field: 'state')]
#[Filter('pluginId')]
#[Filter('state')]
final class ReadIncomingWebhookNeighborsRequest extends ApiRequest
{
    use IncomingWebhookListFields;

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
