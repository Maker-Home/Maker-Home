<?php

declare(strict_types=1);

namespace App\Http\Requests\Hooks;

use App\Enums\IncomingWebhooks\IncomingWebhookListedState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use Illuminate\Validation\Rule;

/**
 * The input of reading the log of incoming webhooks (docs/design.md OPS-13, INT-9): one provider's calls,
 * or the calls in one state, a page at a time.
 */
final class ListIncomingWebhooksRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The fields.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'providerId' => ['sometimes', 'string', 'regex:/^[A-Za-z0-9]{22,64}$/'],
            'state' => ['sometimes', Rule::enum(IncomingWebhookListedState::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only calls to the provider of this id; null for every provider's.
     */
    public function providerId(): ?string
    {
        $providerId = $this->validated('providerId');

        return is_string($providerId) ? $providerId : null;
    }

    /**
     * Only calls in this state; null for every state.
     */
    public function state(): ?IncomingWebhookListedState
    {
        $state = $this->validated('state');

        return is_string($state) ? IncomingWebhookListedState::from($state) : null;
    }
}
