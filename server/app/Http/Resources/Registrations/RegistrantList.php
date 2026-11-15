<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

/**
 * A page of who is registered for an event, the first registered first, canceled ones included (docs/design.md
 * ADM-1).
 */
final readonly class RegistrantList
{
    /**
     * @param  list<Registrant>  $items  The people registered whom the caller may see.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
