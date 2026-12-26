<?php

declare(strict_types=1);

namespace App\Http\Resources\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Support\Contract\Example;
use App\Support\Search\SearchGroupCount;

/**
 * How one group's search copy stands, as the API gives it (ADM-13, ADM-15).
 */
#[Example(['group' => 'people', 'records' => 1042, 'documents' => 1042])]
final readonly class SearchGroupState
{
    /**
     * @param  SearchGroup  $group  The group.
     * @param  int  $records  How many of its records should have a search document now.
     * @param  ?int  $documents  How many documents the engine holds for it. Null where the engine could not say: search is not set up or not working.
     */
    public function __construct(
        public SearchGroup $group,
        public int $records,
        public ?int $documents,
    ) {}

    /**
     * The answer for one group.
     *
     * @param  SearchGroupCount  $count  The group's counts.
     */
    public static function of(SearchGroupCount $count): self
    {
        return new self($count->group, $count->records, $count->documents);
    }
}
