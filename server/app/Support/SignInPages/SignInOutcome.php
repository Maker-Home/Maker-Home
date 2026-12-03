<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use App\Enums\FrontendSignIn\FrontendSignInState;

/**
 * Where a sign-in stands after a step of a flow (docs/design.md API-13, R270): the state, which an
 * operation answers, and beside it the address on the server's pages that a page sends the browser to.
 * Both say the same thing, one for each type of caller, so no controller works one out from the other.
 * A press of a link that signs nobody in answers a {@see LinkActOutcome} the same way.
 */
final readonly class SignInOutcome
{
    /**
     * @param  FrontendSignInState  $state  Signed in, or a second factor asked next.
     * @param  string  $next  The path, with its query, on the server's pages that comes next: once signed
     *                        in, where the sign-in was on its way to, or the set-up of a second factor a
     *                        role holder with none is led to first; otherwise the step's page.
     */
    public function __construct(
        public FrontendSignInState $state,
        public string $next,
    ) {}

    /**
     * Whether the browser is signed in now.
     */
    public function isSignedIn(): bool
    {
        return $this->state === FrontendSignInState::SignedIn;
    }
}
