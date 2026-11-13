<?php

declare(strict_types=1);

namespace App\Http\Resources\Providers;

/**
 * One page of a provider's faults (docs/design.md INT-11, API-5).
 */
final readonly class ProviderFaultList
{
    /**
     * @param  list<ProviderFault>  $items  The faults, the newest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
