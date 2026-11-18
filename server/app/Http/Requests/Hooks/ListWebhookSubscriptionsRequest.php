<?php

declare(strict_types=1);

namespace App\Http\Requests\Hooks;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing the outgoing webhook subscriptions (docs/design.md INT-8, PRM-8): only those that
 * do, or do not, carry personal data, if wanted, and the page.
 */
#[Describes('Only subscriptions that do, or do not, carry personal data.', field: 'carriesPersonalData')]
#[Filter('carriesPersonalData')]
final class ListWebhookSubscriptionsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filter, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'carriesPersonalData' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only subscriptions that do, or do not, carry personal data; null for both.
     */
    public function carriesPersonalData(): ?bool
    {
        $value = $this->validated('carriesPersonalData');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
