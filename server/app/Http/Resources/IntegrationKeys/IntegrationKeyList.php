<?php

declare(strict_types=1);

namespace App\Http\Resources\IntegrationKeys;

/**
 * One page of the integration keys (docs/design.md API-22, INT-14, API-5).
 */
final readonly class IntegrationKeyList
{
    /**
     * @param  list<IntegrationKey>  $items  The keys, the newest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
