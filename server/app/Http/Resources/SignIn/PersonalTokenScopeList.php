<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

/**
 * The values a person may choose for a personal token (docs/design.md API-18, API-5): one page holds them all.
 */
final readonly class PersonalTokenScopeList
{
    /**
     * @param  list<PersonalTokenScope>  $items  Everything first, then the entries in the catalogue's order.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
