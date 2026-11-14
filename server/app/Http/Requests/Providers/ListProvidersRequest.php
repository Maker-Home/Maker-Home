<?php

declare(strict_types=1);

namespace App\Http\Requests\Providers;

use App\Enums\Integrations\ListedCapability;
use App\Enums\Integrations\ProviderState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use Illuminate\Validation\Rule;

/**
 * The input of listing the installed providers (docs/design.md INT-2, ADM-4): one capability's, or one
 * state's, a page at a time.
 */
#[Describes('Only providers of this capability.', field: 'capability')]
#[Describes('Only providers in this state.', field: 'state')]
final class ListProvidersRequest extends ApiRequest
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
            'capability' => ['sometimes', Rule::enum(ListedCapability::class)],
            'state' => ['sometimes', Rule::enum(ProviderState::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only providers of this capability; null for every one.
     */
    public function capability(): ?ListedCapability
    {
        $capability = $this->validated('capability');

        return is_string($capability) ? ListedCapability::from($capability) : null;
    }

    /**
     * Only providers in this state; null for every one.
     */
    public function state(): ?ProviderState
    {
        $state = $this->validated('state');

        return is_string($state) ? ProviderState::from($state) : null;
    }
}
