<?php

declare(strict_types=1);

namespace App\Http\Requests\Plugins;

use App\Enums\Integrations\ListedCapability;
use App\Enums\Integrations\PluginState;
use Illuminate\Validation\Rule;

/**
 * The fields that say which plugins the list of installed plugins keeps (docs/design.md INT-2, ADM-4, ADM-1):
 * only one capability's or one state's plugins, each if wanted, as the list and a plugin's place in it both
 * read them.
 */
trait PluginListFields
{
    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'capability' => ['sometimes', Rule::enum(ListedCapability::class)],
            'state' => ['sometimes', Rule::enum(PluginState::class)],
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
