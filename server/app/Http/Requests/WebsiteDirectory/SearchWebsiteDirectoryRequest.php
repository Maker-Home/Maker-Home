<?php

declare(strict_types=1);

namespace App\Http\Requests\WebsiteDirectory;

use App\Http\Requests\ApiRequest;
use App\Support\Api\PageRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;
use App\Support\Contract\LargestLimit;
use App\Support\Contract\QueryBoolean;

/**
 * The input of searching the website directory (DIR-2, DIR-3): the words, and a small page.
 */
#[Describes('Words to find, separated by spaces, of which the first five are searched for: a person is found whose name, or a value they show, holds every one, ignoring case. Left out, everyone the website directory shows is found.', field: 'words')]
#[Describes('The nextCursor of the page before; left out for the first page.', field: 'cursor')]
#[Describes('The most people a page holds, from 1 to 25; more is brought down to 25.', field: 'limit')]
#[Describes('`true` for the number of people found beside the page, as `totalSize` and `totalSizeIsMore`; left out, nothing is counted.', field: 'returnTotalSize')]
#[InputDefault('limit', self::DEFAULT_LIMIT)]
#[Filter('words', reads: 'name')]
final class SearchWebsiteDirectoryRequest extends ApiRequest
{
    /** How many people a page holds when the caller does not say. */
    public const int DEFAULT_LIMIT = 10;

    /** The most people a page holds: the website directory is read in small pages. */
    public const int MOST_LIMIT = 25;

    /** The most words a search holds. */
    private const int MOST_WORDS = 5;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'words' => ['sometimes', 'string', 'min:1', 'max:100'],
            'cursor' => ['sometimes', 'string', 'max:512'],
            'limit' => ['sometimes', 'integer', 'min:1', new LargestLimit(self::MOST_LIMIT)],
            'returnTotalSize' => ['sometimes', new QueryBoolean],
        ];
    }

    /**
     * The words asked for, the first few, each once.
     *
     * @return list<string>
     */
    public function words(): array
    {
        $words = preg_split('/\s+/u', trim((string) $this->validated('words', '')), -1, PREG_SPLIT_NO_EMPTY);

        return array_slice(array_values(array_unique(is_array($words) ? $words : [])), 0, self::MOST_WORDS);
    }

    /**
     * The page asked for: a limit over the largest is brought down to the largest (AIP-158).
     */
    public function page(): PageRequest
    {
        $cursor = $this->validated('cursor');
        $limit = $this->validated('limit', InputDefault::of(self::class, 'limit'));
        $total = $this->validated('returnTotalSize');

        return new PageRequest(is_string($cursor) ? $cursor : null, is_numeric($limit) ? min((int) $limit, self::MOST_LIMIT) : self::DEFAULT_LIMIT, $total === true || $total === 'true');
    }
}
