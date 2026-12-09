<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendSignIn;

use App\Enums\FrontendSignIn\FrontendSignInState;
use App\Http\Resources\FrontendSignInLinks\OpenedSignInLink;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\SignInPages\SignInOutcome;

/**
 * Where a sign-in stands after a step a first-party frontend passed on (docs/design.md API-13, SEC-2,
 * SEC-69): the one answer of a sign-in step. It carries no token and nothing about the person: a browser
 * signed in asks for its one-time code next, and one asked for a second factor shows the step. A temporary
 * password an admin set opens a link that sets a new password in the browser, and the answer carries it as
 * opening a link answers it, so the frontend draws its new password's page, or the link's second factor's
 * step first.
 */
#[Example(['state' => 'secondFactorNeeded'])]
final readonly class FrontendSignIn
{
    /**
     * @param  FrontendSignInState  $state  Where the sign-in stands, which says the page the frontend draws next.
     * @param  ?OpenedSignInLink  $link  The link a temporary password opened in the browser, of the type
     *                                   `passwordReset`, whose new password the frontend asks next by
     *                                   `setPasswordFromLink`, after the second factor's step for the link where it
     *                                   says so; left out for any other step.
     */
    public function __construct(
        public FrontendSignInState $state,
        #[MayBeLeftOut] public ?OpenedSignInLink $link = null,
    ) {}

    /**
     * The answer for a flow's outcome: its state, and never the page's address beside it.
     *
     * @param  SignInOutcome  $outcome  The outcome.
     * @param  ?OpenedSignInLink  $link  The link a temporary password opened; null for none.
     */
    public static function of(SignInOutcome $outcome, ?OpenedSignInLink $link = null): self
    {
        return new self($outcome->state, $link);
    }
}
