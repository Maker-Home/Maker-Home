<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\SignInPages\HeldGuesses;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Services\RateLimits\SecurityEvents;

/**
 * A password guess held unchecked, written as a security event of the sign-in class counted by target
 * (docs/design.md SEC-28, SEC-63).
 */
final readonly class HeldGuessEvents implements HeldGuesses
{
    /**
     * @param  SecurityEvents  $events  The security events.
     */
    public function __construct(private SecurityEvents $events) {}

    /**
     * Count one guess held.
     *
     * @param  string  $subject  What it was held for.
     * @param  \DateTimeInterface  $endsAt  When the wait that held it ends.
     */
    #[\Override]
    public function held(string $subject, \DateTimeInterface $endsAt): void
    {
        $this->events->countOverLimit(RateLimitClass::SignIn, CountedBy::Target, $subject, $endsAt);
    }
}
