<?php

declare(strict_types=1);

namespace App\Http\Resources\Services;

/**
 * One page of the extra services, the oldest first (docs/design.md SVC-1, API-5).
 */
final readonly class ServiceList
{
    /**
     * @param  list<Service>  $items  The services, the oldest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
