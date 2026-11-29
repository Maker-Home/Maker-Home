<?php

declare(strict_types=1);

namespace App\Http\Requests\Hooks;

use App\Support\Contract\QueryBoolean;

/**
 * The field that says which outgoing webhook subscriptions the list keeps (docs/design.md INT-8, PRM-8,
 * ADM-1): only those that do, or do not, carry personal data, if wanted, as the list and a subscription's
 * place in it both read it.
 */
trait WebhookSubscriptionListFields
{
    /**
     * The rule of the filter.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'carriesPersonalData' => ['sometimes', new QueryBoolean],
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
