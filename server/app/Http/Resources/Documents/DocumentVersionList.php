<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

/**
 * One page of a document's versions, the first first (docs/design.md CNT-4, API-5).
 */
final readonly class DocumentVersionList
{
    /**
     * @param  list<DocumentVersion>  $items  The versions.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
