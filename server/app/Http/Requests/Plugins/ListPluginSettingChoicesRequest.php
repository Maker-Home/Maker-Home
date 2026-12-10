<?php

declare(strict_types=1);

namespace App\Http\Requests\Plugins;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;

/**
 * The input of listing what a plugin's setting may be picked as (docs/design.md INT-17): the plugin's list,
 * as a setting or a field of a map names it, words to search for, and the page.
 */
#[Describes('The plugin\'s list, as a setting of type choice, or a field of a choice map, gives it in `list`.', field: 'list')]
#[Describes('Words each name must hold, ignoring case. Left out for every one.', field: 'search')]
final class ListPluginSettingChoicesRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The list, the words, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'list' => ['required', 'string', 'max:100'],
            'search' => ['sometimes', 'string', 'min:1', 'max:100'],
            ...$this->pageRules(),
        ];
    }

    /**
     * The list asked for.
     */
    public function list(): string
    {
        return (string) $this->validated('list');
    }

    /**
     * The words; null for none.
     */
    public function search(): ?string
    {
        $search = $this->validated('search');

        return is_string($search) && trim($search) !== '' ? trim($search) : null;
    }
}
