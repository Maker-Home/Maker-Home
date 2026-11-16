<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendAuthenticators;

use App\Http\Resources\FrontendAuthenticators\AuthenticatorSetUp;
use App\Models\People\Person;
use App\Services\SecondFactorPages\AuthenticatorSetUpFlows;
use App\Services\SignInPages\SignIns;
use App\Support\FirstParty\FirstPartyRefusals;
use App\Support\Refusal;
use App\Support\SecondFactorPages\QrCodeSvg;
use App\Support\SecondFactorPages\WaitingSetUp;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * Set up an authenticator app (docs/design.md SEC-2, SEC-59, D170): a person begins setting up one of
 * their own on a first-party frontend, and is answered the new secret, as text and as a QR code, this once. It asks a reauthentication each time, which is
 * what lets the set-up go on with no second reauthentication: the secret waits in the browser's session at the sign-in
 * part, for the sign-in session the call came in and for ten minutes, until confirmAuthenticatorSetUp
 * takes the first code the app makes from it. Nothing is stored and nothing is counted until then. A
 * set-up begun again, here or in another tab, replaces the one waiting, as a passkey's set-up begun does.
 * Its steps are {@see AuthenticatorSetUpFlows}'s, which the server's own page runs too.
 *
 * The set-up keeps whether the person had a second factor as it began: one begun on a reauthentication given with
 * the password alone is not confirmed once they have one, set up meanwhile elsewhere (SEC-59). Its rules
 * are the flow's ({@see AuthenticatorSetUpFlows}).
 */
final readonly class BeginAuthenticatorSetUp
{
    /** What the QR code is, for a person who cannot see it. */
    private const string QR_LABEL = 'A QR code for your authenticator app to scan';

    /**
     * @param  AuthenticatorSetUpFlows  $flows  The set-up's steps, which make the secret.
     * @param  SignIns  $signIns  The sign-in session the browser is signed in to.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private AuthenticatorSetUpFlows $flows,
        private SignIns $signIns,
        private ClockInterface $clock,
    ) {}

    /**
     * Begin it.
     *
     * @param  Request  $request  The call, which carries no input, with the browser's session.
     * @param  Person  $personId  The person the path named: the caller.
     * @return AuthenticatorSetUp|Refusal A refusal with code `signInNeeded` where the browser is not
     *                                    signed in, which the first-party step has already answered.
     *
     * @throws \LogicException When the set-up just kept has no id, which it always has.
     */
    public function __invoke(Request $request, Person $personId): AuthenticatorSetUp|Refusal
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return FirstPartyRefusals::signInNeeded();
        }
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $browser = $request->session();
        $new = $this->flows->begin($request, $session);
        WaitingSetUp::drawSecretOnce($browser);
        $setUpId = WaitingSetUp::idOf($browser, $session, $now) ?? throw new \LogicException('A set-up just kept has an id.');

        return new AuthenticatorSetUp(
            $setUpId,
            implode(' ', str_split($new->secret, 4)),
            QrCodeSvg::of($new->setUpAddress, self::QR_LABEL)->markup,
            $now->addSeconds(WaitingSetUp::LIFE_SECONDS),
        );
    }
}
