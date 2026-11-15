<?php

declare(strict_types=1);

namespace App\Http\Resources\Pages;

/**
 * One page of the list of every page, the first made first (docs/design.md CNT-1, API-5).
 */
final readonly class ManagedPageHeadingList
{
    /**
     * @param  list<ManagedPageHeading>  $items  The pages.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
