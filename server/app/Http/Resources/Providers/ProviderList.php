<?php

declare(strict_types=1);

namespace App\Http\Resources\Providers;

/**
 * One page of the installed providers (docs/design.md INT-2, API-5).
 */
final readonly class ProviderList
{
    /**
     * @param  list<Provider>  $items  The providers, in name order.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
