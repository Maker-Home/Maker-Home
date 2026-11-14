<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSecondFactorStep;

use App\Enums\FrontendSignIn\FrontendSignInState;
use App\Http\Requests\FrontendSecondFactorStep\BeginSecondFactorStepRequest;
use App\Http\Resources\FrontendSecondFactorStep\SecondFactorStep;
use App\Services\SecondFactorPages\StepFlows;
use App\Support\Refusal;
use App\Support\SecondFactorPages\StepOutcome;

/**
 * Begin the step after the first factor, for the browser whose handle the call states (docs/design.md
 * SEC-2, SEC-59, API-13, D199): what the person can give their second factor with at the frontend's
 * address, and the options of a passkey challenge where a passkey is one of the ways.
 *
 * The step is the one a sign-in waits at once its password was right, or the one a set-up or reset link
 * waits at once it was pressed, in that same browser. A passkey challenge is made each time a step is
 * begun, kept in the browser's session at the server for its one answer, and allows only the passkeys
 * made at the frontend's address. A person whose passkeys all belong to another address is offered a
 * recovery code and told so, and is never let through on one factor.
 *
 * A sign-in in progress that is gone, has waited too long, or whose person may no longer sign in or has
 * no way to give here, is ended and answered `signInRanOut`, as is a link's step whose link no longer
 * works in this browser. A link whose person has no second factor needs no step: the answer says the new
 * password is needed. Nothing is checked or counted, and nobody is signed in.
 */
final readonly class BeginSecondFactorStep
{
    /**
     * @param  StepFlows  $flows  The step's rules, which the server's step pages run as well.
     */
    public function __construct(private StepFlows $flows) {}

    /**
     * Begin it.
     *
     * @param  BeginSecondFactorStepRequest  $request  Which step, on the browser's session.
     * @return SecondFactorStep|Refusal A refusal with code `signInRanOut` where the step can no longer be passed.
     *
     * @throws \JsonException When the passkey options cannot be written as JSON.
     * @throws \LogicException When the flow answers a begun step as passed other than for a link that needs no second factor, which it never does.
     */
    public function __invoke(BeginSecondFactorStepRequest $request): SecondFactorStep|Refusal
    {
        $begun = $this->flows->begin($request, $request->step());
        if (! $begun instanceof StepOutcome) {
            return SecondFactorStep::of($begun);
        }
        if ($begun->refusal !== null) {
            return $begun->refusal;
        }
        if ($begun->state !== FrontendSignInState::NewPasswordNeeded) {
            throw new \LogicException('A step begun is passed only by a link that needs no second factor.');
        }

        return SecondFactorStep::notNeeded();
    }
}
