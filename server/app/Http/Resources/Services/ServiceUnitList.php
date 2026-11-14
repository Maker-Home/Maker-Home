<?php

declare(strict_types=1);

namespace App\Http\Resources\Services;

/**
 * One page of an extra service's units, the oldest first, retired ones included (docs/design.md SVC-1,
 * SVC-12, API-5).
 */
final readonly class ServiceUnitList
{
    /**
     * @param  list<ServiceUnit>  $items  The units, the oldest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
