<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSecondFactorAgain;

use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\FrontendSignIn\AuthenticationWay;
use App\Enums\FrontendSignIn\SecondFactorAgainState;
use App\Http\Resources\FrontendSecondFactorAgain\SecondFactorAgain;
use App\Services\SecondFactorPages\AgainFlows;
use App\Services\SignInPages\SignIns;
use App\Support\Refusal;
use App\Support\SecondFactorPages\StepOffer;
use Illuminate\Http\Request;

/**
 * Begin giving the second factor again on a first-party frontend (docs/design.md SEC-21, SEC-2, R127):
 * what the browser's person is asked, so that a role's powers that have paused come back. A frontend calls
 * it when an operation was refused `secondFactorNeeded`.
 *
 * The answer is `ask` with the ways the person can give their second factor at this frontend's address,
 * and the options of a passkey challenge where a passkey of this address is one of them, the challenge
 * kept for the browser for its one answer; or `setUpDue` for a person who holds a role or teaches a session and
 * has no second factor, who sets one up, which brings the powers back. On a development machine every
 * person's one way is their password (OPS-37). A person who holds no role, teaches no session and has no second factor
 * has no powers waiting on one, and is refused `noSecondFactor`. The step proves the sign-in session the browser is signed in to, which
 * is the one the token names.
 */
final readonly class BeginSecondFactorAgain
{
    /**
     * @param  AgainFlows  $flows  What is asked, the one rule of the server's step page too.
     * @param  SecondFactorChecks  $checks  A passkey's challenge.
     * @param  SignIns  $signIns  The sign-in session the browser is signed in to.
     */
    public function __construct(
        private AgainFlows $flows,
        private SecondFactorChecks $checks,
        private SignIns $signIns,
    ) {}

    /**
     * Begin it.
     *
     * @param  Request  $request  The call, with the browser's session the handle names.
     * @return SecondFactorAgain|Refusal A refusal with code `noSecondFactor` for a person with nothing to
     *                                   give, or the flow's own refusal.
     *
     * @throws \LogicException When the browser is signed in to no session after the flow found one.
     */
    public function __invoke(Request $request): SecondFactorAgain|Refusal
    {
        $begun = $this->flows->begin($request);
        if ($begun->refusal !== null) {
            return $begun->refusal;
        }
        if ($begun->state === SecondFactorAgainState::SetUpDue) {
            return new SecondFactorAgain(SecondFactorAgainState::SetUpDue, [], null, false);
        }
        if ($begun->state !== SecondFactorAgainState::Ask) {
            return self::nothingToGive();
        }
        if ($begun->ways === [AuthenticationWay::Password]) {
            return new SecondFactorAgain(SecondFactorAgainState::Ask, $begun->ways, null, false);
        }
        $browser = $this->signIns->current() ?? throw new \LogicException('The flow asked the person of a browser that is signed in to no session.');
        $offer = StepOffer::make($this->checks, $request->session(), AgainFlows::STEP, $browser->signedInPerson());
        $options = [];
        foreach ($offer->passkeyOptions ?? [] as $name => $value) {
            $options[(string) $name] = $value;
        }

        return new SecondFactorAgain(SecondFactorAgainState::Ask, $begun->ways, $offer->passkeyOptions === null ? null : $options, $offer->elsewhere);
    }

    /**
     * The refusal for a person who holds no role and has no second factor: no permission needs one.
     */
    private static function nothingToGive(): Refusal
    {
        return new Refusal(
            RefusalCode::NoSecondFactor,
            'You have no second factor set up, and none of your permissions needs one.',
            'The person holds no role and has no second factor, so nothing is asked (SEC-21).',
        );
    }
}
