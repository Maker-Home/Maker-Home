<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

/**
 * One page of the list of every document, the first made first (docs/design.md CNT-1, API-5).
 */
final readonly class ManagedDocumentHeadingList
{
    /**
     * @param  list<ManagedDocumentHeading>  $items  The documents.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
