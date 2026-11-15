<?php

declare(strict_types=1);

namespace App\Http\Resources\Claims;

/**
 * One page of where the people the move brought stand in claiming their records (docs/design.md MIG-4,
 * API-5).
 */
final readonly class ClaimStateList
{
    /**
     * @param  list<ClaimStateEntry>  $items  The people, oldest record first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
