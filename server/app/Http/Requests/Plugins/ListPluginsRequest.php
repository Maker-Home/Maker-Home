<?php

declare(strict_types=1);

namespace App\Http\Requests\Plugins;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the installed plugins (INT-2, ADM-4): one capability's, or one
 * state's, as {@see PluginListFields} reads them, a page at a time.
 */
#[Describes('Only plugins of this capability.', field: 'capability')]
#[Describes('Only plugins in this state.', field: 'state')]
#[Filter('capability')]
final class ListPluginsRequest extends ApiRequest
{
    use PagedRequest;
    use PluginListFields;

    /**
     * The rules of the filters and the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...$this->listRules(),
            ...$this->pageRules(),
        ];
    }
}
