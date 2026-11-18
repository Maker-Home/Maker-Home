<?php

declare(strict_types=1);

namespace App\Http\Requests\Plugins;

use App\Enums\Integrations\ListedCapability;
use App\Enums\Integrations\PluginState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing the installed plugins (docs/design.md INT-2, ADM-4): one capability's, or one
 * state's, a page at a time.
 */
#[Describes('Only plugins of this capability.', field: 'capability')]
#[Describes('Only plugins in this state.', field: 'state')]
#[Filter('capability')]
final class ListPluginsRequest extends ApiRequest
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
            'state' => ['sometimes', Rule::enum(PluginState::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only plugins of this capability; null for every one.
     */
    public function capability(): ?ListedCapability
    {
        $capability = $this->validated('capability');

        return is_string($capability) ? ListedCapability::from($capability) : null;
    }

    /**
     * Only plugins in this state; null for every one.
     */
    public function state(): ?PluginState
    {
        $state = $this->validated('state');

        return is_string($state) ? PluginState::from($state) : null;
    }
}
