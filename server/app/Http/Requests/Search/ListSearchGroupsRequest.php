<?php

declare(strict_types=1);

namespace App\Http\Requests\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;

/**
 * The input of listing the groups of a search (ADM-13): the words, the groups to ask, how many
 * lines at most each group answers, and the page. A page holds every group when its size is not sent.
 */
#[Describes('The words to find, one to eight with spaces between. A group matches only the fields the caller may see for every record of it.', field: 'search')]
#[Describes('Only these groups, by their keys with a comma between, as `people,events`. Left out for every group. A group the caller may not search gives no lines.', field: 'groups')]
#[Describes('How many lines at most each group answers, from 1 to 10.', field: 'resultLimit')]
#[InputDefault('resultLimit', self::DEFAULT_LINE_LIMIT)]
#[Filter('search', reads: 'results')]
#[Filter('groups', reads: 'group')]
final class ListSearchGroupsRequest extends ApiRequest
{
    use PagedRequest;
    use SearchWordsField;

    /** The most lines a group answers here. */
    public const int MOST_LINES = 10;

    /** How many lines a group answers when the caller does not say. */
    public const int DEFAULT_LINE_LIMIT = 5;

    /**
     * The words, the groups and the limit.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        $group = '(?:'.implode('|', array_map(static fn (SearchGroup $group): string => $group->value, SearchGroup::cases())).')';

        return [
            ...$this->searchRules(),
            'groups' => ['sometimes', 'string', 'max:512', 'regex:/^'.$group.'(?:,'.$group.')*$/'],
            'resultLimit' => ['sometimes', 'integer', 'min:1', 'max:'.self::MOST_LINES],
            ...$this->pageRules(),
        ];
    }

    /**
     * The most groups a page holds: every group, so one page holds them all.
     *
     * @return positive-int
     */
    protected function largestLimit(): int
    {
        return count(SearchGroup::cases());
    }

    /**
     * The groups asked for, each once, in the fixed order of the groups; null for every group.
     *
     * @return ?list<SearchGroup>
     */
    public function groups(): ?array
    {
        $groups = $this->validated('groups');
        if (! is_string($groups)) {
            return null;
        }
        $named = explode(',', $groups);

        return array_values(array_filter(SearchGroup::cases(), static fn (SearchGroup $group): bool => in_array($group->value, $named, true)));
    }

    /**
     * How many lines at most each group answers.
     */
    public function resultLimit(): int
    {
        $limit = $this->validated('resultLimit');

        return is_numeric($limit) ? (int) $limit : (int) InputDefault::of(self::class, 'resultLimit');
    }
}
