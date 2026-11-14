<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\People\SignInAddresses;
use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\FrontendSignIn\FrontendSignInState;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignInPages\LinkKind;
use App\Enums\SignInPages\PasswordCheck;
use App\Models\People\Person;
use App\Models\SignInPages\SignInLink;
use App\Support\Api\AddressFacts;
use App\Support\Api\RefusalResponse;
use App\Support\Refusal;
use App\Support\SecondFactorPages\StepRefused;
use App\Support\SignInPages\LinkFacts;
use App\Support\SignInPages\LinkOpened;
use App\Support\SignInPages\LinkPresses;
use App\Support\SignInPages\OpenedLink;
use App\Support\SignInPages\SampleAdmin;
use App\Support\SignInPages\SignInInProgress;
use App\Support\SignInPages\SignInOutcome;
use App\Support\SignInPages\SignInPagesAddresses;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * The flows of signing in with a password and of a sign-in or reset link (docs/design.md API-13, SEC-2,
 * SEC-16, SEC-20, SEC-32, SEC-63, R96, R99, R141, R270): each rule written once, for the server's pages
 * and for the operations by which a first-party frontend passes on what a person typed. A page redirects
 * to the address an outcome carries; an operation answers its state. No controller holds a rule.
 *
 * A password is counted, slowed and checked by {@see PasswordProofs}, with the same work whether or not
 * the address is on file, and a refusal never says which part was wrong. A right password shorter than
 * the account now asks signs nobody in (R99). A link asked is answered at once, the same for every
 * address, and whether one goes is the worker's to decide. Opening a link never acts: it is kept in the
 * browser's session by its public id, and a press uses it up and goes on from the factor it proved in one
 * transaction, so a link signs in once. A link that sets a password, for a person who has a second
 * factor, changes nothing until that factor is given in the same browser for that link (SEC-2, R141).
 * A second press from the same browser moments later, after the first or crossing it, is signed in to
 * the session the first started and goes where the first went (R96); the flow, and never a controller,
 * notes the session and the address for it.
 *
 * Where a call came through a first-party frontend's key and the browser is not known to the address
 * typed, it is held to the key's own numbers as well ({@see KeyAttemptLimits}), and a link asked through
 * one is counted by its targets here ({@see SignInLinkLimits}), its source having been counted by the API
 * layer. A call of the server's pages names no key: their middleware counted its link's targets, and
 * nothing more is counted. A flow keeps no state and is not a singleton.
 */
final readonly class SignInFlows
{
    /** What a wrong address or password is told: never which. */
    public const string WRONG = 'That address and password do not go together. Check both, or ask for a sign-in link.';

    /** What a link that does not work is told, whether it was never given, has been used or has run out. */
    public const string LINK_NOT_WORKING = 'This link does not work: it has been used, it has run out, or it was never one of ours. Ask for a new one.';

    /**
     * @param  SignInAccounts  $accounts  Who an address or a link names, as a person who may sign in.
     * @param  PasswordProofs  $passwordProofs  Checks a password, counting and slowing guesses at one address.
     * @param  WrongPasswords  $wrongPasswords  How long a held password waits.
     * @param  SignIns  $signIns  Signs the browser in.
     * @param  LinkAsks  $asks  Asks for a link.
     * @param  SampleAdmin  $sampleAdmin  The short name a developer's machine takes for its sample admin.
     * @param  DevelopmentSignIns  $development  Whether it is the sample admin's sign-in there.
     * @param  KnownBrowsers  $known  Whether the browser has signed in with an address before.
     * @param  KeyAttemptLimits  $keyLimits  The numbers a frontend's key is held to.
     * @param  SignInLinkLimits  $linkLimits  The counts by target of a link asked through a key.
     * @param  SignInLinks  $links  The links.
     * @param  SignInAddresses  $signInAddresses  The address a link's page names.
     * @param  Passwords  $passwords  What a password must be.
     * @param  PasswordChanges  $changes  Sets a password.
     * @param  SecondFactorStep  $secondFactor  The step after the first factor.
     * @param  ConnectionInterface  $database  The one transaction of a press.
     * @param  ClockInterface  $clock  When a link was proven.
     */
    public function __construct(
        private SignInAccounts $accounts,
        private PasswordProofs $passwordProofs,
        private WrongPasswords $wrongPasswords,
        private SignIns $signIns,
        private LinkAsks $asks,
        private SampleAdmin $sampleAdmin,
        private DevelopmentSignIns $development,
        private KnownBrowsers $known,
        private KeyAttemptLimits $keyLimits,
        private SignInLinkLimits $linkLimits,
        private SignInLinks $links,
        private SignInAddresses $signInAddresses,
        private Passwords $passwords,
        private PasswordChanges $changes,
        private SecondFactorStep $secondFactor,
        private ConnectionInterface $database,
        private ClockInterface $clock,
    ) {}

    /**
     * The address a typed address stands for, as {@see byPassword()} looks it up and counts it: what a
     * form puts back after a refusal.
     *
     * @param  string  $typed  The address typed, trimmed.
     */
    public function addressOf(string $typed): string
    {
        return $this->sampleAdmin->addressFor($typed);
    }

    /**
     * Sign in with a password. Run outside any transaction, as the count of guesses asks.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  string  $typed  The address typed, trimmed.
     * @param  string  $password  The password typed.
     * @return SignInOutcome|Refusal|RefusalResponse Signed in, or the second factor next; a refusal with code
     *                                               `signInRefused` for an address and a password that do not go together, the same for an
     *                                               address on file and one that is not; `passwordTooShort` for a right password shorter than
     *                                               the account now asks; `overLimit` while a wait after wrong passwords runs or past the day's
     *                                               ceiling for the address, with the words that say so and the seconds to wait where there are
     *                                               some, or past a frontend's key's number. Each names the field `password`.
     *
     * @throws \LogicException When a transaction is open.
     */
    public function byPassword(Request $request, string $typed, #[\SensitiveParameter] string $password): SignInOutcome|Refusal|RefusalResponse
    {
        $address = $this->addressOf($typed);
        $person = $this->accounts->byAddress($address);
        if ($this->keyLimits->keyOf($request) !== null && ! $this->known->hasSignedInAs($request, $address)) {
            $over = $this->keyLimits->passwordCheck($request);
            if ($over !== null) {
                return $over;
            }
        }
        $checked = $this->passwordProofs->check($request, $person, $address, $password);
        if ($checked === PasswordCheck::Held) {
            return $this->held($request, $address);
        }
        if ($person === null || $checked === PasswordCheck::Wrong) {
            return new Refusal(RefusalCode::SignInRefused, self::WRONG, 'The address and the password do not go together.', ['password' => self::WRONG]);
        }
        if ($checked === PasswordCheck::TooShort) {
            return new Refusal(RefusalCode::PasswordTooShort, PasswordProofs::TOO_SHORT, 'The password is shorter than the account now asks; a reset link sets a new one.', ['password' => PasswordProofs::TOO_SHORT]);
        }
        if ($this->development->appliesTo($person, $password)) {
            return $this->signIns->developmentSignIn($request, $person);
        }

        return $this->signIns->firstFactor($request, $person, SignInFactor::Password);
    }

    /**
     * Ask for a sign-in link or a link that sets a new password, for an address typed: the job that
     * decides whether one goes is pushed, the same for every address.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  string  $address  The address typed.
     * @param  LinkKind  $kind  {@see LinkKind::SignIn} or {@see LinkKind::Reset}.
     * @param  ?string  $landsAt  Where the link lands, for one asked through a first-party frontend, as
     *                            {@see SignInPagesAddresses::frontendLanding()} gives it; null for the server's pages.
     * @return true|RefusalResponse True once asked; a refusal with code `overLimit` and the seconds to wait
     *                              for a call through a key past one of its link's numbers, the same for an address on file and
     *                              one that is not. A call of the server's pages is never refused here.
     */
    public function askLink(Request $request, string $address, LinkKind $kind, ?string $landsAt = null): true|RefusalResponse
    {
        if ($this->keyLimits->keyOf($request) !== null) {
            if (! $this->known->hasSignedInAs($request, $address)) {
                $over = $this->keyLimits->linkRequest($request);
                if ($over !== null) {
                    return $over;
                }
            }
            $over = $this->linkLimits->byTarget($request, $address);
            if ($over !== null) {
                return $over;
            }
        }
        $this->asks->ask($request, $address, $kind, $landsAt);

        return true;
    }

    /**
     * Open a link: while it still works, it is kept in the browser's session by its public id, and
     * nothing else is done.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  string  $secret  The link's secret, as its address carried it.
     * @param  LinkKind  ...$kinds  The kinds the caller opens; none, for every kind.
     * @return LinkOpened|Refusal The link's kind and its page; a refusal with code `linkNotWorking` for a
     *                            link that was never given, has been used, has run out, or is of another kind, the same for
     *                            each, and then any link the session kept is forgotten.
     */
    public function openLink(Request $request, #[\SensitiveParameter] string $secret, LinkKind ...$kinds): LinkOpened|Refusal
    {
        $link = $this->links->opened($secret);
        if ($link === null || ($kinds !== [] && ! in_array($link->kind, $kinds, true))) {
            OpenedLink::forget($request->session());

            return self::linkNotWorking();
        }
        OpenedLink::keep($request->session(), $link->public_id);

        return new LinkOpened($link->kind, match ($link->kind) {
            LinkKind::SignIn => SignInPagesAddresses::EMAILED_LINK,
            LinkKind::SetUp, LinkKind::Reset => SignInPagesAddresses::NEW_PASSWORD,
            LinkKind::FreshProof => SignInPagesAddresses::FRESH_PROOF_LINK,
            LinkKind::SignInAddress => SignInPagesAddresses::CONFIRM_ADDRESS,
            LinkKind::SecurityProof => SignInPagesAddresses::SECURITY_LINK,
            LinkKind::UndoSignInAddress => SignInPagesAddresses::UNDO_ADDRESS,
            LinkKind::MessageAddress => SignInPagesAddresses::CONFIRM_MESSAGE_ADDRESS,
        });
    }

    /**
     * What the link the browser opened says before it is pressed, while it still works and names a
     * person who may sign in. Nothing is changed.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  LinkKind  ...$kinds  The kinds the caller takes.
     * @return LinkFacts|Refusal A refusal with code `linkNotWorking` when no such link is open in the
     *                           browser, or its person may no longer sign in.
     */
    public function openedFacts(Request $request, LinkKind ...$kinds): LinkFacts|Refusal
    {
        $link = $this->links->openedIn($request->session(), ...$kinds);
        $person = $link === null ? null : $this->accounts->byKey($link->person_id);
        if ($link === null || $person === null) {
            return self::linkNotWorking();
        }
        $current = $this->signIns->current();

        return new LinkFacts(
            $link->kind,
            $person->name,
            $this->signInAddresses->of($person)?->value,
            $current !== null && $current->person_id !== $person->id ? $current->signedInPerson()->name : null,
            $this->passwords->leastLength($person),
            $this->passwords->suggestedLength($person),
            self::setsPassword($link) ? $this->secondFactor->forLink($link) : null,
        );
    }

    /**
     * Press the sign-in link the browser opened: it is used up, and the sign-in goes on from the factor it
     * proved, in one transaction. A second press from the same browser moments later is answered as the
     * first. Run outside any transaction.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @return SignInOutcome|Refusal Signed in, or the second factor next; a refusal with code
     *                               `linkNotWorking` when no sign-in link works in this browser and none was pressed in it moments
     *                               ago, or its person may no longer sign in.
     */
    public function pressLink(Request $request): SignInOutcome|Refusal
    {
        LinkPresses::takeStated($request);
        $session = $request->session();
        $link = $this->links->openedIn($session, LinkKind::SignIn);
        $person = $link === null ? null : $this->accounts->byKey($link->person_id);
        if ($link === null || $person === null) {
            return $this->pressedAgain($request, LinkKind::SignIn) ?? self::linkNotWorking();
        }
        $outcome = $this->database->transaction(function () use ($link, $person, $request): ?SignInOutcome {
            if (! $this->links->claim($link, $request->session())) {
                return null;
            }
            $outcome = $this->signIns->firstFactor($request, $person, SignInFactor::EmailedLink);
            $this->noteStarted($request, $link, $person, $outcome);

            return $outcome;
        });
        OpenedLink::forget($session);

        return $outcome ?? $this->pressedAgain($request, LinkKind::SignIn) ?? self::linkNotWorking();
    }

    /**
     * Set a new password from the set-up or reset link the browser opened: the link is used up, the
     * password set, every other browser's sign-in session of the person ended, and the browser signed in,
     * in one transaction; with the emailed link alone for a person who has no second factor, and with the
     * link and the second factor given for it for one who has. Until that factor is given nothing is
     * changed and the link stays unused. A second press moments later sets nothing again and is answered
     * as the first. Run outside any transaction.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  string  $password  The new password.
     * @return SignInOutcome|Refusal Signed in, with the set-up of a second factor next for a role holder
     *                               signed in from a set-up link who has none; the second factor next, given for the link, with
     *                               nothing changed. A refusal with code `malformed` naming `password` for one the account does not
     *                               take; `linkNotWorking` when no such link works in this browser and none was pressed in it
     *                               moments ago, its person may no longer sign in, or the step refused to finish.
     */
    public function setPassword(Request $request, #[\SensitiveParameter] string $password): SignInOutcome|Refusal
    {
        LinkPresses::takeStated($request);
        $session = $request->session();
        $link = $this->links->openedIn($session, LinkKind::SetUp, LinkKind::Reset);
        $person = $link === null ? null : $this->accounts->byKey($link->person_id);
        if ($link === null || $person === null) {
            return $this->pressedAgain($request, LinkKind::SetUp, LinkKind::Reset) ?? self::linkNotWorking();
        }
        $refusal = $this->passwords->refusalOf($person, $password);
        if ($refusal !== null) {
            return new Refusal(RefusalCode::Malformed, $refusal, 'The password is not one the account takes.', ['password' => $refusal]);
        }
        $step = $this->secondFactor->forLink($link);
        if ($step !== null) {
            return new SignInOutcome(FrontendSignInState::SecondFactorNeeded, $step);
        }
        $secondFactor = $this->secondFactor->linkProof($link);
        try {
            $outcome = $this->database->transaction(function () use ($link, $person, $password, $request, $secondFactor): ?SignInOutcome {
                if (! $this->links->claim($link, $request->session())) {
                    return null;
                }
                $this->changes->change($person, $password, null, $request);
                $outcome = $secondFactor === null ? $this->signIns->firstFactor($request, $person, SignInFactor::EmailedLink) : $this->signInWithBoth($request, $person, $secondFactor);
                $outcome = $this->onward($link, $person, $outcome);
                $this->noteStarted($request, $link, $person, $outcome);

                return $outcome;
            });
        } catch (StepRefused) {
            $outcome = null;
        }
        OpenedLink::forget($session);

        return $outcome ?? $this->pressedAgain($request, LinkKind::SetUp, LinkKind::Reset) ?? self::linkNotWorking();
    }

    /**
     * The refusal of a link that does not work, the same for each reason.
     */
    public static function linkNotWorking(): Refusal
    {
        return new Refusal(RefusalCode::LinkNotWorking, self::LINK_NOT_WORKING, 'The link has been used, has run out, was never given, or is not open in this browser.');
    }

    /**
     * The answer to a password held unchecked: the words the pages say, with the seconds to wait where a
     * wait after wrong passwords runs, and none past the day's ceiling, which waits for a link.
     *
     * @param  Request  $request  The request.
     * @param  string  $address  The address the guess was counted against.
     */
    private function held(Request $request, string $address): RefusalResponse
    {
        $words = $this->passwordProofs->heldWords($request, $address);
        $seconds = $this->wrongPasswords->pastCeiling($request, $address) ? 0 : $this->wrongPasswords->secondsLeft($request, $address);

        return new RefusalResponse(
            new Refusal(RefusalCode::OverLimit, $words, 'The password was not checked: too many wrong ones for this address.', ['password' => $words]),
            $seconds > 0 ? ['Retry-After' => (string) $seconds] : [],
        );
    }

    /**
     * Note, in a press's transaction, the sign-in session the press signed the browser in to and where it
     * went, so a second press is answered as this one was (R96): only where the browser is signed in now
     * as the link's person, and not part way through a sign-in.
     *
     * @param  Request  $request  The press.
     * @param  SignInLink  $link  The link, just claimed.
     * @param  Person  $person  Its person.
     * @param  SignInOutcome  $outcome  Where the press went.
     */
    private function noteStarted(Request $request, SignInLink $link, Person $person, SignInOutcome $outcome): void
    {
        $started = $this->signIns->current();
        if (SignInInProgress::of($request->session()) === null && $started !== null && $started->person_id === $person->id) {
            $this->links->recordStarted($link, $started, $outcome->next);
        }
    }

    /**
     * Where a second press of a link this browser pressed moments ago goes, setting nothing again,
     * whether it came after the first or crossed it and lost the claim: signed in to the session the
     * first started, where the first went; to the step after the first factor, when the first went there;
     * null when there was no such press (R96).
     *
     * @param  Request  $request  The press.
     * @param  LinkKind  ...$kinds  The kinds the press takes.
     */
    private function pressedAgain(Request $request, LinkKind ...$kinds): ?SignInOutcome
    {
        $link = $this->links->recentPress($request->session(), ...$kinds);
        if ($link === null) {
            return null;
        }
        $person = null;
        if (self::setsPassword($link)) {
            $person = $this->accounts->byKey($link->person_id);
            if ($person === null) {
                return null;
            }
        }
        if ($this->signIns->signInAgain($request, $link->started_sign_in_session_id)) {
            $next = $link->went_to;
            if ($next === null) {
                $next = $this->signIns->returnAddress($request);
                if ($person !== null) {
                    $next = $this->onwardAddress($link, $person, $next);
                }
            }

            return new SignInOutcome(FrontendSignInState::SignedIn, $next);
        }
        $inProgress = SignInInProgress::of($request->session());
        $step = $inProgress === null ? null : $this->secondFactor->forSignIn($inProgress);

        return $step === null ? null : new SignInOutcome(FrontendSignInState::SecondFactorNeeded, $step);
    }

    /**
     * Sign the browser in with the emailed link and the second factor given for it.
     *
     * @param  Request  $request  The request.
     * @param  Person  $person  The person, who may sign in.
     * @param  SignInFactor  $secondFactor  The second factor given for the link.
     *
     * @throws StepRefused When the step refuses, as `noCredential`, a person who may no longer sign in:
     *                     the press's transaction rolls back, so no password is set and the link is left
     *                     unused.
     */
    private function signInWithBoth(Request $request, Person $person, SignInFactor $secondFactor): SignInOutcome
    {
        $signIn = new SignInInProgress($person->publicId(), SignInFactor::EmailedLink, CarbonImmutable::instance($this->clock->now())->utc());
        $session = $this->secondFactor->finishSignIn($signIn, $secondFactor, $this->signIns->deviceOf($request), AddressFacts::of($request)->callerAddress());
        if ($session instanceof Refusal) {
            throw new StepRefused($session);
        }
        $this->signIns->signIn($request, $session);

        return new SignInOutcome(FrontendSignInState::SignedIn, $this->signIns->returnAddress($request));
    }

    /**
     * Where a press goes once signed in: a person signed in from a set-up link who must set up a second
     * factor is led there first.
     *
     * @param  SignInLink  $link  The link pressed.
     * @param  Person  $person  Its person.
     * @param  SignInOutcome  $outcome  Where the sign-in goes otherwise.
     */
    private function onward(SignInLink $link, Person $person, SignInOutcome $outcome): SignInOutcome
    {
        return new SignInOutcome($outcome->state, $this->onwardAddress($link, $person, $outcome->next));
    }

    /**
     * The address a press goes on to once signed in ({@see onward()}).
     *
     * @param  SignInLink  $link  The link pressed.
     * @param  Person  $person  Its person.
     * @param  string  $next  Where the sign-in goes otherwise.
     */
    private function onwardAddress(SignInLink $link, Person $person, string $next): string
    {
        return $link->kind === LinkKind::SetUp && $next === SignInPagesAddresses::SECURITY ? $this->secondFactor->forSetUp($person) ?? $next : $next;
    }

    /**
     * Whether a link sets a password: a set-up link or a reset link.
     *
     * @param  SignInLink  $link  The link.
     */
    private static function setsPassword(SignInLink $link): bool
    {
        return $link->kind === LinkKind::SetUp || $link->kind === LinkKind::Reset;
    }
}
