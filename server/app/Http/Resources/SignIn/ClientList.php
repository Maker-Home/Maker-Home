<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

/**
 * One page of the registered clients (docs/design.md API-14, API-5).
 */
final readonly class ClientList
{
    /**
     * @param  list<Client>  $items  The clients, the newest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
