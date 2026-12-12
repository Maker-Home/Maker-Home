<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendAuthenticators;

use App\Http\Requests\FrontendAuthenticators\ConfirmAuthenticatorSetUpRequest;
use App\Http\Resources\FrontendAuthenticators\AuthenticatorApp;
use App\Http\Resources\FrontendAuthenticators\ConfirmedAuthenticator;
use App\Models\People\Person;
use App\Services\SecondFactorPages\AuthenticatorSetUpFlows;
use App\Services\SignInPages\SignIns;
use App\Support\Api\RefusalResponse;
use App\Support\FirstParty\FirstPartyRefusals;
use App\Support\Refusal;

/**
 * Confirm a new authenticator app with the first code it made (docs/design.md SEC-2, SEC-59, R97, R128,
 * D170), on a first-party frontend: the app is stored, the code counts as the second factor proven in the
 * browser's sign-in session, the secret leaves the browser's session, and the person's new recovery codes
 * are answered, this once. Every factor set up comes with a new set, which replaces the one they had.
 *
 * It asks no reauthentication: the set-up that waits in this browser, for this sign-in session, begun with one
 * by beginAuthenticatorSetUp, is the gate. Where none waits, where a newer set-up replaced the one named,
 * and where the set-up was begun while the person had no second factor and they have one now, set up
 * meanwhile elsewhere, it is not found, and the person begins again (SEC-59). A wrong code is `invalidArgument`
 * naming `code` and leaves the set-up waiting. The code is counted as an answer to a second factor before
 * it is checked, outside any transaction, so that the count stands when the call is refused: the call
 * keeps its own transactions, and the service opens the one that stores the app. The same confirm sent
 * again once it went through, while the set-up would still have waited, is answered with the app it
 * stored and no recovery codes, which are answered once.
 *
 * Should the answer be lost on its way, the app is stored and its recovery codes were never seen: the
 * person makes new ones with makeRecoveryCodes. Every rule of it is {@see AuthenticatorSetUpFlows}'s,
 * which the server's own page runs too.
 */
final readonly class ConfirmAuthenticatorSetUp
{
    /**
     * @param  AuthenticatorSetUpFlows  $flows  The set-up's steps.
     * @param  SignIns  $signIns  The sign-in session the browser is signed in to.
     */
    public function __construct(
        private AuthenticatorSetUpFlows $flows,
        private SignIns $signIns,
    ) {}

    /**
     * Confirm it.
     *
     * @param  ConfirmAuthenticatorSetUpRequest  $request  The set-up, the app's name and its first code, with the browser's session.
     * @param  Person  $personId  The person the path named: the caller.
     * @return ConfirmedAuthenticator|RefusalResponse|Refusal A refusal with code `notFound` where no set-up
     *                                                        of an app waits under the id named, or one
     *                                                        waits that began before the person had the
     *                                                        factor they have now; `invalidArgument` naming
     *                                                        `name` or `code` for a name of no characters
     *                                                        or a wrong code; `overLimit`, with
     *                                                        `Retry-After`, while a wait after too many
     *                                                        wrong answers runs; `signInNeeded` where the
     *                                                        browser is not signed in, which the
     *                                                        first-party step has already answered.
     *                                                        A second press whose app was removed since
     *                                                        is not found.
     *
     * @throws \LogicException When the app just stored cannot be read back, or a transaction is open.
     */
    public function __invoke(ConfirmAuthenticatorSetUpRequest $request, Person $personId): ConfirmedAuthenticator|RefusalResponse|Refusal
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return FirstPartyRefusals::signInNeeded();
        }
        $outcome = $this->flows->confirm($request, $session, $request->setUpId(), $request->name(), $request->code());
        if ($outcome->result instanceof Refusal) {
            return $outcome->waitSeconds > 0 ? new RefusalResponse($outcome->result, ['Retry-After' => (string) $outcome->waitSeconds]) : $outcome->result;
        }

        return new ConfirmedAuthenticator(AuthenticatorApp::of($outcome->result, $personId), $outcome->setUp === null ? [] : $outcome->setUp->recoveryCodes, $personId->publicId());
    }
}
