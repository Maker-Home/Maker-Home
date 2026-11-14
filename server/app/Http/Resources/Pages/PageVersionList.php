<?php

declare(strict_types=1);

namespace App\Http\Resources\Pages;

/**
 * One page of a page's versions, the first first (docs/design.md CNT-4, API-5).
 */
final readonly class PageVersionList
{
    /**
     * @param  list<PageVersion>  $items  The versions.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
