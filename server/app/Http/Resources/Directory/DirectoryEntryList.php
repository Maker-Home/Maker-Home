<?php

declare(strict_types=1);

namespace App\Http\Resources\Directory;

/**
 * One page of a search of the member directory, in name order (docs/design.md DIR-3, API-5). It carries
 * no count: a person the directory does not show is in no page and in no number.
 */
final readonly class DirectoryEntryList
{
    /**
     * @param  list<DirectoryEntry>  $items  The people found, in name order.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page. A page may be short and still have one.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
