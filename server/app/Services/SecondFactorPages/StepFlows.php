<?php

declare(strict_types=1);

namespace App\Services\SecondFactorPages;

use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\FrontendSignIn\FrontendSignInState;
use App\Enums\FrontendSignIn\SecondFactorStepType;
use App\Enums\SecondFactor\SecondFactorType;
use App\Enums\SignInPages\LinkType;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Services\SecondFactor\WrongAnswers;
use App\Services\SignInPages\SignInAccounts;
use App\Services\SignInPages\SignInChallenges;
use App\Services\SignInPages\SignInLinks;
use App\Services\SignInPages\SignIns;
use App\Support\Api\AddressDetails;
use App\Support\Refusal;
use App\Support\SecondFactorPages\KeptInBrowser;
use App\Support\SecondFactorPages\SecondFactorPagesUrls;
use App\Support\SecondFactorPages\StepOffer;
use App\Support\SecondFactorPages\StepOutcome;
use App\Support\SignInPages\SignInInProgress;
use App\Support\SignInPages\SignInPagesUrls;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Request;

/**
 * The step after the first factor, for a sign-in and for a set-up or reset link (docs/design.md SEC-2,
 * SEC-20, SEC-61, API-13, D117, D199, R96, R128, R270): the one home of its rules, which the step's pages
 * and the first-party operations both call. Each answers a typed outcome, never a page: a {@see StepOffer}
 * where the step is to be shown, and a {@see StepOutcome} that carries the state an operation answers
 * and the address a page sends the browser to. It works on the request's own browser session, which is
 * the pages' session for a page and the session a browser handle names for an operation.
 *
 * A sign-in in progress is finished only once its answer is right: the answer is checked first, since a
 * check counts and claims outside any transaction, and then one transaction of the flow's own starts the
 * sign-in session with both factors, signs the browser in, which gives its session a new id, ends the
 * one it held before and announces a new device. The flow then writes the note that answers a second
 * press of the same answer ({@see SignInPresses}), under the fingerprint the press came with and the one
 * of the new session id. A press is known by the SHA-256 of its session id, or, where the first-party
 * step did not know the handle a press stated and gave it a new one, by the SHA-256 of the handle as
 * stated, which the step keeps on the request under {@see PRESSED_AS}: so a press that arrives twice
 * with the old handle finds the note, and no handle is adopted. At a link's step the right answer is
 * kept in the browser's session for that link, and the link stays unused until the new password is set;
 * an answer pressed again while it is kept goes on with nothing checked or counted.
 *
 * While a challenge plugin is on, an answer from a caller who is nobody is sent with a passing answer to
 * the challenge of signing in, judged before the answer is checked or counted, as every public step of
 * signing in is ({@see SignInChallenges}); a press answered as the first was is not asked again.
 *
 * The flow keeps no state and is made afresh for each request: it is not registered as a singleton.
 */
final readonly class StepFlows
{
    /** The request attribute the first-party step keeps the SHA-256 of a handle it did not know under, as hex. */
    public const string PRESSED_AS = 'mh.pressedAs';

    /** What the person is told when their sign-in in progress has run out. */
    private const string RAN_OUT = 'That sign-in has expired. Sign in again.';

    /** What a person is told who has a second factor and no way to give it at this address. */
    public const string NO_WAY_HERE = 'Your second factor cannot be verified here: your passkey works only at the address where you created it, and you have no recovery code left. Sign in there, or ask an admin to reset your second factor.';

    /** What the person is told when the link the step was for no longer works. */
    private const string LINK_GONE = 'That link has already been used or has expired. Ask for a new one.';

    /**
     * @param  SecondFactorChecks  $checks  The ways a person can prove, and a passkey's challenge.
     * @param  SecondFactorPagesStep  $step  Checks the answer, finishes the sign-in and keeps a link's reauthentication.
     * @param  SignIns  $signIns  Signs the browser in.
     * @param  SignInPresses  $presses  The note a first press leaves, and its look-up.
     * @param  SignInLinks  $links  The link the browser opened.
     * @param  SignInAccounts  $accounts  The person a link names, while they may sign in.
     * @param  ConnectionResolverInterface  $connections  The one transaction a sign-in is finished in. Its default connection is asked at each call.
     * @param  WrongAnswers  $wrongAnswers  How long a wait after too many wrong answers still runs.
     * @param  SignInChallenges  $challenges  The challenge a caller who is nobody answers first.
     */
    public function __construct(
        private SecondFactorChecks $checks,
        private SecondFactorPagesStep $step,
        private SignIns $signIns,
        private SignInPresses $presses,
        private SignInLinks $links,
        private SignInAccounts $accounts,
        private ConnectionResolverInterface $connections,
        private WrongAnswers $wrongAnswers,
        private SignInChallenges $challenges,
    ) {}

    /**
     * Begin a step: what it offers, its passkey challenge kept in the browser's session; or, where it
     * cannot be shown, where the browser goes instead. A sign-in in progress that is gone, has run out,
     * or whose person may no longer sign in is ended and taken out of the browser's session. A link step
     * whose link no longer works is ended; one whose person has no second factor set up needs no step and
     * goes on to the new password. A person who has one set up and no way to give it here, at either step,
     * is answered `signInRanOut` in words that say why and what to do ({@see NO_WAY_HERE}), and the step
     * ends: never read as having none.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  SecondFactorStepType  $step  Which step.
     */
    public function begin(Request $request, SecondFactorStepType $step): StepOffer|StepOutcome
    {
        return match ($step) {
            SecondFactorStepType::SignIn => $this->beginSignIn($request),
            SecondFactorStepType::Link => $this->beginLink($request),
        };
    }

    /**
     * Answer a step.
     *
     * At a sign-in: the browser signed in, with the address it goes back to; the answer wrong, with the
     * check's refusal (`invalidArgument` with the field at fault, or `overLimit` with the wait); or the sign-in
     * ended with `signInRanOut`. With no sign-in in progress, the same answer pressed again within seconds
     * signs the browser in again to the session the first press started, and any other answer ends it.
     *
     * At a link's step: the new password needed, with its page; the answer wrong; or the step ended with
     * `signInRanOut` where the link no longer works.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  SecondFactorStepType  $step  Which step.
     * @param  SecondFactorType  $way  What the person answered with.
     * @param  string  $answer  The code as typed, or the browser's credential as JSON.
     * @param  ?string  $ceremony  What the server kept of the passkey's challenge, for a passkey ({@see takeCeremony()}).
     * @param  ?string  $challengeAnswer  The answer to the challenge of signing in, as sent; null for none. Without
     *                                    a passing one, where it is asked, the step is answered wrong with a
     *                                    refusal with code `challengeNeeded`, or `unavailable` where it cannot be judged.
     *
     * @throws \RuntimeException When a change of the person's factors holds their lock past the wait.
     */
    public function answer(Request $request, SecondFactorStepType $step, SecondFactorType $way, #[\SensitiveParameter] string $answer, ?string $ceremony, #[\SensitiveParameter] ?string $challengeAnswer): StepOutcome
    {
        return match ($step) {
            SecondFactorStepType::SignIn => $this->answerSignIn($request, $way, $answer, $ceremony, $challengeAnswer),
            SecondFactorStepType::Link => $this->answerLink($request, $way, $answer, $ceremony, $challengeAnswer),
        };
    }

    /**
     * The passkey challenge a step's offer kept in the browser's session, taken out for its one answer;
     * null when none is kept.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  SecondFactorStepType  $step  Which step.
     */
    public function takeCeremony(Request $request, SecondFactorStepType $step): ?string
    {
        return KeptInBrowser::takeCeremony($request->session(), $step->value);
    }

    /**
     * The sign-in step begun.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    private function beginSignIn(Request $request): StepOffer|StepOutcome
    {
        $signIn = SignInInProgress::of($request->session());
        $person = $signIn === null ? null : $this->step->personSigningIn($signIn);
        if (! $person instanceof Person) {
            return $this->ranOut($request);
        }
        $offer = StepOffer::make($this->checks, $request->session(), SecondFactorStepType::SignIn->value, $person);
        if ($offer->ways === []) {
            if ($this->step->getSignInStep($signIn) === null) {
                return $this->ranOut($request);
            }
            SignInInProgress::forget($request->session());

            return self::noWayHere();
        }

        return $offer;
    }

    /**
     * The link's step begun.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    private function beginLink(Request $request): StepOffer|StepOutcome
    {
        [$link, $person] = $this->opened($request);
        if ($link === null || $person === null) {
            return self::linkGone();
        }
        if ($this->step->getLinkStep($link) === null) {
            return StepOutcome::passed(FrontendSignInState::NewPasswordNeeded, SignInPagesUrls::NEW_PASSWORD);
        }
        $offer = StepOffer::make($this->checks, $request->session(), SecondFactorStepType::Link->value, $person);

        return $offer->ways === [] ? self::noWayHere() : $offer;
    }

    /**
     * The sign-in step answered.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  SecondFactorType  $way  What the person answered with.
     * @param  string  $answer  The code, or the browser's credential.
     * @param  ?string  $ceremony  The passkey's challenge, as kept.
     * @param  ?string  $challengeAnswer  The answer to the challenge of signing in; null for none.
     *
     * @throws \RuntimeException When a change of the person's factors holds their lock past the wait.
     */
    private function answerSignIn(Request $request, SecondFactorType $way, #[\SensitiveParameter] string $answer, ?string $ceremony, #[\SensitiveParameter] ?string $challengeAnswer): StepOutcome
    {
        $pressedAs = self::pressedAs($request);
        $from = AddressDetails::of($request)->callerAddress();
        $signIn = SignInInProgress::of($request->session());
        if ($signIn === null) {
            $pressed = $this->presses->recallAs($pressedAs, $way, $answer, $from);

            return $pressed !== null && $this->signIns->signInAgain($request, $pressed['session'])
                ? StepOutcome::passed(FrontendSignInState::SignedIn, $pressed['address'])
                : $this->ranOut($request);
        }
        $person = $this->step->personSigningIn($signIn);
        if ($person instanceof Refusal) {
            return $this->ranOut($request);
        }
        $unchallenged = $this->challenges->check($request, $challengeAnswer);
        if ($unchallenged !== null) {
            return StepOutcome::wrong($unchallenged, SecondFactorPagesUrls::SIGN_IN_STEP);
        }
        $checked = $this->step->check($person, $way, $answer, $ceremony);
        if ($checked instanceof Refusal) {
            return StepOutcome::wrong($checked, SecondFactorPagesUrls::SIGN_IN_STEP, $this->wrongAnswers->waitOf($checked, $person));
        }
        $device = $this->signIns->deviceOf($request);
        $session = $this->connections->connection()->transaction(function () use ($request, $signIn, $way, $device, $from): SignInSession|Refusal {
            $session = $this->step->finishSignIn($signIn, $way->signInFactor(), $device, $from);
            if (! $session instanceof Refusal) {
                $this->signIns->signIn($request, $session);
            }

            return $session;
        });
        if ($session instanceof Refusal) {
            return $session->code === RefusalCode::NoCredential ? $this->ranOut($request) : StepOutcome::wrong($session, SecondFactorPagesUrls::SIGN_IN_STEP);
        }
        SignInInProgress::forget($request->session());
        $url = $this->signIns->returnUrl($request);
        $this->presses->noteAs([$pressedAs, SignInPresses::fingerprintOf($request->session()->getId())], $way, $answer, $session->id, $url);

        return StepOutcome::passed(FrontendSignInState::SignedIn, $url);
    }

    /**
     * The link's step answered.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  SecondFactorType  $way  What the person answered with.
     * @param  string  $answer  The code, or the browser's credential.
     * @param  ?string  $ceremony  The passkey's challenge, as kept.
     * @param  ?string  $challengeAnswer  The answer to the challenge of signing in; null for none.
     */
    private function answerLink(Request $request, SecondFactorType $way, #[\SensitiveParameter] string $answer, ?string $ceremony, #[\SensitiveParameter] ?string $challengeAnswer): StepOutcome
    {
        [$link, $person] = $this->opened($request);
        if ($link === null || $person === null) {
            return self::linkGone();
        }
        $next = StepOutcome::passed(FrontendSignInState::NewPasswordNeeded, SignInPagesUrls::NEW_PASSWORD);
        if ($this->step->linkReauthenticationKept($link)) {
            return $next;
        }
        $unchallenged = $this->challenges->check($request, $challengeAnswer);
        if ($unchallenged !== null) {
            return StepOutcome::wrong($unchallenged, SecondFactorPagesUrls::LINK_STEP);
        }
        $checked = $this->step->check($person, $way, $answer, $ceremony);
        if ($checked instanceof Refusal) {
            return StepOutcome::wrong($checked, SecondFactorPagesUrls::LINK_STEP, $this->wrongAnswers->waitOf($checked, $person));
        }
        $this->step->keepLinkReauthentication($link, $way->signInFactor());

        return $next;
    }

    /**
     * End the sign-in in progress: take it out of the browser's session, with the line that says it ran
     * out where one was there to run out.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    private function ranOut(Request $request): StepOutcome
    {
        $notice = SignInInProgress::of($request->session()) === null ? null : self::RAN_OUT;
        SignInInProgress::forget($request->session());

        return StepOutcome::ended(
            new Refusal(RefusalCode::SignInRanOut, self::RAN_OUT, 'No sign-in waits for its second factor in this browser, or it waited too long, or its person may no longer sign in.'),
            SignInPagesUrls::SIGN_IN,
            $notice,
        );
    }

    /**
     * The end of a step for a person who has a second factor set up and no way to give it here: every
     * passkey belongs to another address and no recovery code is left. Whether a step is needed is asked
     * of whether a factor is set up, never of the ways offered here, so such a person is never read as
     * having none (SEC-2, SEC-61).
     */
    private static function noWayHere(): StepOutcome
    {
        return StepOutcome::ended(
            new Refusal(RefusalCode::SignInRanOut, self::NO_WAY_HERE, 'The person has a second factor set up and no way to give it at this address: their passkeys belong to another address and no recovery code is left.'),
            SignInPagesUrls::SIGN_IN,
            self::NO_WAY_HERE,
        );
    }

    /**
     * The end of a link's step whose link no longer works.
     */
    private static function linkGone(): StepOutcome
    {
        return StepOutcome::ended(
            new Refusal(RefusalCode::SignInRanOut, self::LINK_GONE, 'No set-up or reset link that still works is open in this browser.'),
            SignInPagesUrls::LINK_NOT_WORKING,
            null,
        );
    }

    /**
     * The set-up or reset link the browser opened, with its person; nulls when either is not there.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @return array{0: ?SignInLink, 1: ?Person}
     */
    private function opened(Request $request): array
    {
        $link = $this->links->openedIn($request->session(), ...LinkType::SETS_PASSWORD);

        return $link === null ? [null, null] : [$link, $this->accounts->byKey($link->person_id)];
    }

    /**
     * The fingerprint a press is known by: the one the first-party step kept for a handle it did not
     * know, or else that of the session id the press came with.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    private static function pressedAs(Request $request): string
    {
        $stated = $request->attributes->get(self::PRESSED_AS);

        return is_string($stated) && preg_match('/^[0-9a-f]{64}$/', $stated) === 1 ? $stated : SignInPresses::fingerprintOf($request->session()->getId());
    }
}
