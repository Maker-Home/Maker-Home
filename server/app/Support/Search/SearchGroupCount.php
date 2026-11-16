<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\Enums\Catalogue\SearchGroup;

/**
 * How one group's copy stands (docs/design.md ADM-13, R602): how many of its records should have a
 * search document, and how many documents the engine holds for it.
 */
final readonly class SearchGroupCount
{
    /**
     * @param  SearchGroup  $group  The group.
     * @param  int  $records  How many of its records should have a document now.
     * @param  ?int  $documents  How many documents the engine holds for it; null where the engine could not say.
     */
    public function __construct(
        public SearchGroup $group,
        public int $records,
        public ?int $documents,
    ) {}
}
