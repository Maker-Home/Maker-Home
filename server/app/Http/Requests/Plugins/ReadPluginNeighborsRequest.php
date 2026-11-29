<?php

declare(strict_types=1);

namespace App\Http\Requests\Plugins;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of a plugin's place in the list of installed plugins (docs/design.md ADM-1, INT-2): the list's own
 * filters, each optional, as {@see PluginListFields} reads them for the list, and no page.
 */
#[Describes('Only plugins of this capability.', field: 'capability')]
#[Describes('Only plugins in this state.', field: 'state')]
#[Filter('capability')]
final class ReadPluginNeighborsRequest extends ApiRequest
{
    use PluginListFields;

    /**
     * The list's filters.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->listRules();
    }
}
