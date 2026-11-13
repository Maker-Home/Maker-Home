<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

/**
 * One page of the browsers a person is signed in on (docs/design.md SEC-21, API-5).
 */
final readonly class SignInSessionList
{
    /**
     * @param  list<SignInSession>  $items  The sessions, the newest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
