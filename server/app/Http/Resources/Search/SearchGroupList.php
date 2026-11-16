<?php

declare(strict_types=1);

namespace App\Http\Resources\Search;

/**
 * The groups a search found lines in (docs/design.md ADM-13), in the fixed order of the groups.
 */
final readonly class SearchGroupList
{
    /**
     * @param  list<SearchGroupResults>  $items  The groups that have lines, in the fixed order.
     */
    public function __construct(
        public array $items,
    ) {}
}
