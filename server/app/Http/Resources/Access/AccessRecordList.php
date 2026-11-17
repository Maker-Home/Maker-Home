<?php

declare(strict_types=1);

namespace App\Http\Resources\Access;

/**
 * One page of the access record (docs/design.md ACC-13, API-5).
 */
final readonly class AccessRecordList
{
    /**
     * @param  list<AccessRecord>  $items  The entries, newest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
