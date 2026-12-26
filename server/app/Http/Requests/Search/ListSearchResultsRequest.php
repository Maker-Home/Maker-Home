<?php

declare(strict_types=1);

namespace App\Http\Requests\Search;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;
use App\Support\Contract\LargestLimit;
use App\Support\Contract\QueryBoolean;

/**
 * The input of one group's lines of a search (ADM-13, API-5): the words, and the page, of
 * 50 lines at most.
 */
#[Describes('The words to find, one to eight with spaces between, as given for the page before.', field: 'search')]
#[Describes('The `nextCursor` of the page before, given for these words and this group alone.', field: 'cursor')]
#[Describes('How many lines at most, from 1 to 50; more is brought down to 50.', field: 'limit')]
#[Describes('`true` for the list\'s total beside the page, as `totalSize` and `totalSizeIsMore`; left out, nothing is counted.', field: 'returnTotalSize')]
#[InputDefault('limit', self::MOST_LINES)]
#[Filter('search', reads: 'title')]
final class ListSearchResultsRequest extends ApiRequest
{
    use SearchWordsField;

    /** The most lines one page holds, and how many when the caller does not say. */
    public const int MOST_LINES = 50;

    /**
     * The words, the cursor and the limit.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...$this->searchRules(),
            'cursor' => ['sometimes', 'string', 'max:512'],
            'limit' => ['sometimes', 'integer', 'min:1', new LargestLimit(self::MOST_LINES)],
            'returnTotalSize' => ['sometimes', new QueryBoolean],
        ];
    }

    /**
     * The `nextCursor` of the page before; null for the first page.
     */
    public function cursor(): ?string
    {
        $cursor = $this->validated('cursor');

        return is_string($cursor) ? $cursor : null;
    }

    /**
     * How many lines at most: a limit over the largest is brought down to the largest (AIP-158).
     */
    public function limit(): int
    {
        $limit = $this->validated('limit');

        return is_numeric($limit) ? min((int) $limit, self::MOST_LINES) : (int) InputDefault::of(self::class, 'limit');
    }

    /**
     * Whether the page carries the list's total.
     */
    public function returnTotalSize(): bool
    {
        $total = $this->validated('returnTotalSize');

        return $total === true || $total === 'true';
    }
}
