<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendAuthenticators;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\FrontendAuthenticators\ConfirmAuthenticatorSetUpRequest;
use App\Http\Resources\FrontendAuthenticators\AuthenticatorApp;
use App\Http\Resources\FrontendAuthenticators\ConfirmedAuthenticator;
use App\Models\People\Person;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SecondFactor\WrongAnswers;
use App\Services\SignInPages\SignIns;
use App\Support\Api\RefusalResponse;
use App\Support\FirstParty\FirstPartyRefusals;
use App\Support\Refusal;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SecondFactorPages\WaitingSetUp;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * Confirm a new authenticator app with the first code it made (docs/design.md SEC-2, SEC-59, R97, D170),
 * on a first-party frontend: the app is stored, the code counts as the second factor proven in the
 * browser's sign-in session, the secret leaves the browser's session, and the person's new recovery codes
 * are answered, this once. Every factor set up comes with a new set, which replaces the one they had.
 *
 * It asks no fresh proof: the set-up that waits in this browser, for this sign-in session, begun with one
 * by beginAuthenticatorSetUp, is the gate. Where none waits, where a newer set-up replaced the one named,
 * and where the set-up was begun while the person had no second factor and they have one now, set up
 * meanwhile elsewhere, it is not found, and the person begins again (SEC-59). A wrong code is `malformed`
 * naming `code` and leaves the set-up waiting. The code is counted as an answer to a second factor before
 * it is checked, outside any transaction, so that the count stands when the call is refused: the call
 * keeps its own transactions, and the service opens the one that stores the app.
 *
 * Should the answer be lost on its way, the app is stored and its recovery codes were never seen: the
 * person makes new ones with makeRecoveryCodes.
 */
final readonly class ConfirmAuthenticatorSetUp
{
    /** What a person whose set-up no longer waits is told. */
    private const string NOT_WAITING = 'That set-up is no longer waiting. Begin setting up the app again.';

    /** What a person whose set-up began before they had a second factor, and who has one now, is told. */
    private const string BEGUN_WITHOUT_FACTOR = 'You have set up a second factor since this set-up began. Begin setting up the app again.';

    /**
     * @param  SecondFactorService  $factors  Stores the app.
     * @param  SignIns  $signIns  The sign-in session the browser is signed in to.
     * @param  ClockInterface  $clock  The time now.
     * @param  WrongAnswers  $wrongAnswers  How long a wait after too many wrong answers still runs.
     */
    public function __construct(
        private SecondFactorService $factors,
        private SignIns $signIns,
        private ClockInterface $clock,
        private WrongAnswers $wrongAnswers,
    ) {}

    /**
     * Confirm it.
     *
     * @param  ConfirmAuthenticatorSetUpRequest  $request  The set-up, the app's name and its first code, with the browser's session.
     * @param  Person  $personId  The person the path named: the caller.
     * @return ConfirmedAuthenticator|RefusalResponse|Refusal A refusal with code `notFound` where no set-up
     *                                                        of an app waits under the id named, or one
     *                                                        waits that began before the person had the
     *                                                        factor they have now; `malformed` naming
     *                                                        `name` or `code` for a name of no characters
     *                                                        or a wrong code; `overLimit`, with
     *                                                        `Retry-After`, while a wait after too many
     *                                                        wrong answers runs; `signInNeeded` where the
     *                                                        browser is not signed in, which the
     *                                                        first-party step has already answered.
     *
     * @throws \LogicException When the app just stored cannot be read back.
     */
    public function __invoke(ConfirmAuthenticatorSetUpRequest $request, Person $personId): ConfirmedAuthenticator|RefusalResponse|Refusal
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return FirstPartyRefusals::signInNeeded();
        }
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $browser = $request->session();
        $other = WaitingSetUp::otherThan($browser, $session, $request->setUpId(), $now);
        if ($other !== null) {
            return self::notWaiting($other === SecondFactorPagesAddresses::FACTORS ? self::NOT_WAITING : WaitingSetUp::REPLACED);
        }
        $hadSecondFactor = ! WaitingSetUp::begunWithoutSecondFactor($browser, $session, $now);
        $waiting = WaitingSetUp::authenticatorOf($browser, $session, $now);
        if ($waiting === null) {
            return self::notWaiting(self::NOT_WAITING);
        }
        $setUp = $this->factors->setUpAuthenticator($personId, $request->name(), $waiting->secret, $request->code(), $session, $hadSecondFactor);
        if ($setUp instanceof Refusal && $setUp->code === RefusalCode::FreshProofNeeded) {
            WaitingSetUp::forget($browser);

            return self::notWaiting(self::BEGUN_WITHOUT_FACTOR);
        }
        if ($setUp instanceof Refusal) {
            $wait = $this->wrongAnswers->waitOf($setUp, $personId, $session);

            return $wait > 0 ? new RefusalResponse($setUp, ['Retry-After' => (string) $wait]) : $setUp;
        }
        WaitingSetUp::forget($browser);
        $authenticator = $this->factors->findAuthenticator($personId, $setUp->id->value) ?? throw new \LogicException('The app just stored is read back.');

        return new ConfirmedAuthenticator(AuthenticatorApp::of($authenticator), $setUp->recoveryCodes);
    }

    /**
     * The answer for a set-up that does not wait under the id named.
     *
     * @param  string  $words  What the person is told.
     */
    private static function notWaiting(string $words): Refusal
    {
        return new Refusal(RefusalCode::NotFound, $words, 'No set-up of an authenticator app waits under this setUpId for this browser and sign-in session: none was begun, it ran out, a newer one replaced it, or it began before the person had the second factor they have now. Begin it again with beginAuthenticatorSetUp.');
    }
}
