<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

/**
 * One page of the saved views a caller is given, their own and those shared with them (docs/design.md
 * REP-3, API-5).
 */
final readonly class SavedViewList
{
    /**
     * @param  list<SavedView>  $items  The views, the oldest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
