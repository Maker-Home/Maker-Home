<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendSignIn;

use App\Enums\FrontendSignIn\FrontendSignInState;
use App\Support\Contract\Example;
use App\Support\SignInPages\SignInOutcome;

/**
 * Where a sign-in stands after a step a first-party frontend passed on (docs/design.md API-13, SEC-2):
 * the one answer of a sign-in step. It carries no token and nothing about the person: a browser signed in
 * asks for its one-time code next, and one asked for a second factor shows the step.
 */
#[Example(['state' => 'secondFactorNeeded'])]
final readonly class FrontendSignIn
{
    /**
     * @param  FrontendSignInState  $state  Where the sign-in stands, which says the page the frontend draws next.
     */
    public function __construct(
        public FrontendSignInState $state,
    ) {}

    /**
     * The answer for a flow's outcome: its state, and never the page's address beside it.
     *
     * @param  SignInOutcome  $outcome  The outcome.
     */
    public static function of(SignInOutcome $outcome): self
    {
        return new self($outcome->state);
    }
}
