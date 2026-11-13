<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

/**
 * One page of a person's personal tokens (docs/design.md API-18, API-5).
 */
final readonly class PersonalTokenList
{
    /**
     * @param  list<PersonalToken>  $items  The tokens, the newest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
