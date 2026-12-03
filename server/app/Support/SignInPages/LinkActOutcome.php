<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

/**
 * What a press of a link that acts and signs nobody in did (docs/design.md API-13, MEM-21, SEC-14, R96):
 * it confirmed a new sign-in address, undid a change of it, or confirmed an address for messages, or it
 * was the same press again moments later. A page redirects to {@see $next}, the page that says it is
 * done; an operation answers that it was done, with no body.
 */
final readonly class LinkActOutcome
{
    /**
     * @param  string  $next  The path, on the server's pages, of the page that says it is done.
     */
    public function __construct(public string $next) {}
}
