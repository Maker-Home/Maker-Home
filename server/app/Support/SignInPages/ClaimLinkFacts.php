<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

/**
 * What the page a claim's link opens says before it is pressed (docs/design.md MIG-4, W-72, SEC-20):
 * nothing of the record, which is shown only once the sign-in is set, and only what a first password
 * must be.
 */
final readonly class ClaimLinkFacts
{
    /**
     * @param  int  $minPasswordLength  The least length of the password, in characters.
     * @param  ?int  $suggestedPasswordLength  The length suggested beside it; null where none is.
     */
    public function __construct(
        public int $minPasswordLength,
        public ?int $suggestedPasswordLength,
    ) {}
}
