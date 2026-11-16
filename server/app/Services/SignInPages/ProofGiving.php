<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\SignIn\FreshProofs;
use App\Contracts\SignIn\SecondFactorStep;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SecondFactor\SecondFactorType;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignInPages\LinkType;
use App\Enums\SignInPages\PasswordCheck;
use App\Enums\SignInPages\SecurityChange;
use App\Models\People\Person;
use App\Models\SignIn\FreshProof;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Services\SecondFactor\WrongAnswers;
use App\Services\SecondFactorPages\SecondFactorPagesStep;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SecondFactorPages\SecondPress;
use App\Support\SignInPages\OpenedLink;
use App\Support\SignInPages\ProofOutcome;
use App\Support\SignInPages\SignInPagesAddresses;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * Giving a fresh proof (docs/design.md SEC-59, API-13, R91, R96, R128, D199): the one flow the server's
 * proof pages and a first-party frontend's operations both run, so each rule of a proof has one home. It
 * answers a {@see ProofOutcome}: the proof or the refusal, and the page's next address beside it.
 *
 * A proof is given only by the browser signed in to the session that asked for it, while it waits, and
 * only by a person who may still sign in. A browser signed in to another session while it waits is told
 * that it must sign in again (`signInNeeded`), and the pages send it back to the client with that error;
 * anything else is not found. A proof asked with no return address is one a first-party frontend asked
 * for its own dialog: it is given only on a call that came through such a frontend (the request carries
 * the frontend's address under `mh.firstPartyOrigin`), and the server's pages answer it as a link that
 * does not work.
 *
 * A person who has a second factor proves with it and with nothing else; one who has none proves with
 * their password or with an emailed link pressed in the same browser. A proof for one of the changes in
 * {@see PASSWORD_IN_USE}, by a person who has a password, also asks the password in use beside a second
 * factor, checked through {@see SecurityProofs} before the factor, so a signed-in browser and a recovery
 * code never stand in for a password; where the way is the password, it is the password in use. Such a
 * proof is never given by an emailed link: no link is sent for it and none gives it ({@see linkProves()}),
 * so a signed-in browser and the mailbox never stand in for the password in use either. On the
 * server's pages a proof given by password or by link gives the browser's session a new id and a new
 * forgery secret, as a sign-in does; one given with a second factor does not. On a call through a
 * first-party frontend no proof gives the browser a new handle. A press given with a second factor or a
 * password is noted ({@see SecondPress}), and a link's press is recorded on the link, so a second press
 * within seconds is answered as the first and nothing is checked again. On a call through a
 * first-party frontend the sample admin of a developer's machine, who proves with the sample password,
 * also has the development sign-in recorded again, so the one answer of the frontend's dialog brings the
 * role's powers back too, as the step of the second factor again does on the pages (R127).
 *
 * Each guess is counted before it is checked, outside any transaction (R97), so these steps are called
 * outside one and open their own. It keeps no state and is made anew for each request.
 */
final readonly class ProofGiving
{
    /** The step's name, under which a second press is noted and a passkey's challenge kept. */
    public const string STEP = 'proof';

    /**
     * The operations whose proof also asks the password in use of a person who has one, each with the
     * change it makes (SEC-59): the page that makes either change asks it too.
     *
     * @var array<string, SecurityChange>
     */
    public const array PASSWORD_IN_USE = [
        'changeOwnPassword' => SecurityChange::Password,
        'requestOwnSignInAddressChange' => SecurityChange::SignInAddress,
    ];

    /** The field the password in use is named by in what is refused. */
    public const string PASSWORD_IN_USE_FIELD = 'passwordInUse';

    /** The request attribute a first-party frontend's call carries its address under. */
    public const string FIRST_PARTY_ORIGIN = 'mh.firstPartyOrigin';

    /** What a wrong password is told. */
    private const string WRONG_PASSWORD = 'That is not your password.';

    /**
     * @param  ConnectionInterface  $database  The transaction a link's proof is given in.
     * @param  FreshProofs  $proofs  Finds and gives the proof.
     * @param  SignInAccounts  $accounts  The person who proves, while they may sign in.
     * @param  PasswordProofs  $passwords  Checks a password, counting and slowing guesses.
     * @param  Passwords  $storedPasswords  Whether the person has a password.
     * @param  SecurityProofs  $security  Checks the password in use, and what guesses are counted against.
     * @param  SecondFactorStep  $secondFactor  The step for a person who has a second factor.
     * @param  SecondFactorPagesStep  $step  Checks a second factor and gives the proof with it.
     * @param  LinkMessages  $messages  Sends a proof's link.
     * @param  SignInLinks  $links  The link the browser opened.
     * @param  SignIns  $signIns  The session the browser is signed in to.
     * @param  DevelopmentSignIns  $development  Whether the person is the sample admin, here.
     * @param  SignInSessions  $sessions  Records the development sign-in again.
     * @param  ClockInterface  $clock  The time now.
     * @param  WrongAnswers  $wrongAnswers  How long a wait after too many wrong second-factor answers still runs.
     */
    public function __construct(
        private ConnectionInterface $database,
        private FreshProofs $proofs,
        private SignInAccounts $accounts,
        private PasswordProofs $passwords,
        private Passwords $storedPasswords,
        private SecurityProofs $security,
        private SecondFactorStep $secondFactor,
        private SecondFactorPagesStep $step,
        private LinkMessages $messages,
        private SignInLinks $links,
        private SignIns $signIns,
        private DevelopmentSignIns $development,
        private SignInSessions $sessions,
        private ClockInterface $clock,
        private WrongAnswers $wrongAnswers,
    ) {}

    /**
     * The proof, while it waits to be given by this browser; otherwise why not.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  string  $proofId  The proof's id.
     */
    public function waiting(Request $request, string $proofId): ProofOutcome
    {
        $found = $this->awaiting($request, $proofId);

        return $found instanceof ProofOutcome ? $found : ProofOutcome::waiting($found[0]);
    }

    /**
     * Whether a proof also asks the password in use: it is for one of {@see PASSWORD_IN_USE} and its
     * person has a password.
     *
     * @param  FreshProof  $proof  The proof.
     */
    public function asksPasswordInUse(FreshProof $proof): bool
    {
        $person = isset(self::PASSWORD_IN_USE[$proof->operation]) ? $this->accounts->ofProof($proof) : null;

        return $person !== null && $this->storedPasswords->has($person);
    }

    /**
     * The ways a person who has no second factor may give a proof, as the server's proof page and a
     * first-party frontend's dialog both offer them: their password, where they have one, and an emailed
     * link where a link may give it ({@see linkProves()}). None for a person who has a second factor, whom
     * the step offers its own ways, nor for one who may no longer sign in.
     *
     * @param  FreshProof  $proof  The proof.
     * @return list<SignInFactor> Of {@see SignInFactor::Password} and {@see SignInFactor::EmailedLink}, in that order.
     */
    public function waysFor(FreshProof $proof): array
    {
        $person = $this->secondFactor->forProof($proof) === null ? $this->accounts->ofProof($proof) : null;
        if ($person === null) {
            return [];
        }
        $ways = $this->storedPasswords->has($person) ? [SignInFactor::Password] : [];
        if ($this->linkProves($proof)) {
            $ways[] = SignInFactor::EmailedLink;
        }

        return $ways;
    }

    /**
     * Whether an emailed link may give a proof: never one that also asks the password in use (SEC-59), so
     * a person who has a password changes it, or their sign-in address, only with it.
     *
     * @param  FreshProof  $proof  The proof.
     */
    public function linkProves(FreshProof $proof): bool
    {
        return ! $this->asksPasswordInUse($proof);
    }

    /**
     * Give the proof with the password, for a person who has no second factor.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  string  $proofId  The proof's id.
     * @param  string  $password  The password as typed.
     * @return ProofOutcome Given, back to the client; or, back at the form, `overLimit` while guesses at the
     *                      address are held, `malformed` naming `password` for a wrong one, and
     *                      `passwordTooShort` for a right one shorter than the account now asks; or
     *                      `secondFactorNeeded`, on to the step, for a person who has a second factor.
     *
     * @throws \LogicException When a transaction is open, since a guess is counted outside any.
     */
    public function byPassword(Request $request, string $proofId, #[\SensitiveParameter] string $password): ProofOutcome
    {
        $again = $this->pressedBefore($request, $proofId);
        if ($again !== null) {
            return $again;
        }
        $found = $this->awaiting($request, $proofId);
        if ($found instanceof ProofOutcome) {
            return $found;
        }
        [$proof, $person, $browser] = $found;
        $this->signIns->knowAsSignedIn($request, $person);
        $countedAs = $this->security->countedAs($person);
        $checked = $this->passwords->check($request, $person, $countedAs, $password);
        if ($checked !== PasswordCheck::Right) {
            return ProofOutcome::back($this->passwordRefused($request, $checked, 'password', $countedAs), SignInPagesAddresses::FRESH_PROOF.$proof->public_id);
        }
        $step = $this->secondFactor->forProof($proof);
        if ($step !== null) {
            return ProofOutcome::onTo(self::secondFactorNeeded(), $step);
        }
        $given = $this->proofs->give($proof, $browser, SignInFactor::Password);
        if ($given instanceof Refusal) {
            return ProofOutcome::onTo($given, SignInPagesAddresses::LINK_NOT_WORKING);
        }
        if ($this->isFirstParty($request) && $this->development->appliesTo($person, $password)) {
            $this->sessions->prove($browser, SignInFactor::DevelopmentSignIn);
        }
        $outcome = $this->givenIn($request, $given);
        SecondPress::note($request->session(), self::STEP, $browser->public_id.'|'.$proofId, $outcome->next, $this->now());

        return $outcome;
    }

    /**
     * Give the proof with a second factor, and with the password in use where the proof asks it.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  string  $proofId  The proof's id.
     * @param  SecondFactorType  $way  What the person answered with.
     * @param  string  $answer  The code as typed, or the browser's credential as JSON.
     * @param  ?string  $ceremony  What the server kept of the passkey's challenge, for a passkey.
     * @param  string  $passwordInUse  The password in use as typed; empty where none was sent.
     * @return ProofOutcome Given, back to the client, also for a second press of a right answer within
     *                      seconds; or, back at the step, the check's own refusal, or for the password in
     *                      use `malformed`, `overLimit` or `passwordTooShort` naming `passwordInUse`.
     *
     * @throws \LogicException When a transaction is open, since a guess is counted outside any.
     */
    public function bySecondFactor(Request $request, string $proofId, SecondFactorType $way, #[\SensitiveParameter] string $answer, ?string $ceremony, #[\SensitiveParameter] string $passwordInUse = ''): ProofOutcome
    {
        $again = $this->pressedBefore($request, $proofId);
        if ($again !== null) {
            return $again;
        }
        $found = $this->awaiting($request, $proofId);
        if ($found instanceof ProofOutcome) {
            return $found;
        }
        [$proof, , $session] = $found;
        $form = SecondFactorPagesAddresses::PROOF_STEP.$proof->public_id;
        if ($this->asksPasswordInUse($proof)) {
            $refused = $this->passwordInUseRefused($request, $session, self::PASSWORD_IN_USE[$proof->operation], $passwordInUse);
            if ($refused !== null) {
                return ProofOutcome::back($refused, $form);
            }
        }
        $checked = $this->step->check($session, $way, $answer, $ceremony);
        if ($checked instanceof Refusal) {
            return ProofOutcome::back($checked, $form, $this->wrongAnswers->waitOf($checked, $session->signedInPerson(), $session));
        }
        $given = $this->step->finishProof($proof, $session, $way->signInFactor());
        if ($given instanceof Refusal) {
            return ProofOutcome::onTo($given, SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $back = self::toClient($given);
        SecondPress::note($request->session(), self::STEP, $session->public_id.'|'.$proofId, $back, $this->now());

        return ProofOutcome::given($given, $back);
    }

    /**
     * Send a new emailed link that gives the proof, for a person who has no second factor.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  string  $proofId  The proof's id.
     * @return ProofOutcome Still waiting, back at the proof's page, once the link is sent; or
     *                      `secondFactorNeeded`, on to the step, and no link, since a link never proves
     *                      a person who has a second factor; or `linkNotWorking`, and no link, for a proof
     *                      that also asks the password in use ({@see linkProves()}).
     */
    public function sendLink(Request $request, string $proofId): ProofOutcome
    {
        $found = $this->awaiting($request, $proofId);
        if ($found instanceof ProofOutcome) {
            return $found;
        }
        [$proof, $person] = $found;
        if (! $this->linkProves($proof)) {
            return ProofOutcome::onTo(self::passwordInUseAsked(), SignInPagesAddresses::FRESH_PROOF.$proof->public_id);
        }
        $step = $this->secondFactor->forProof($proof);
        if ($step !== null) {
            return ProofOutcome::onTo(self::secondFactorNeeded(), $step);
        }
        $this->messages->sendFreshProof($person, $proof, $this->linkLanding($request));

        return ProofOutcome::waiting($proof, SignInPagesAddresses::FRESH_PROOF.$proof->public_id);
    }

    /**
     * Open a proof's emailed link by its secret, keeping it in the browser's session for the press, as
     * the pages' link address does: what a first-party frontend's landing page passes on. Opening gives
     * nothing.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  string  $secret  The link's secret.
     * @return ProofOutcome As {@see opened()} answers.
     */
    public function openLink(Request $request, #[\SensitiveParameter] string $secret): ProofOutcome
    {
        $link = $this->links->opened($secret);
        if ($link === null || $link->type !== LinkType::FreshProof) {
            OpenedLink::forget($request->session());

            return ProofOutcome::onTo(self::linkNotWorking(), SignInPagesAddresses::LINK_NOT_WORKING);
        }
        OpenedLink::keep($request->session(), $link->public_id);

        return $this->opened($request);
    }

    /**
     * The proof the link this browser opened gives, while both can still be used.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @return ProofOutcome Waiting, for the page to say what is about to be done; otherwise `linkNotWorking`,
     *                      or `signInNeeded` where the proof waits for a session this browser is not
     *                      signed in to, each on to the page that says a link does not work.
     */
    public function opened(Request $request): ProofOutcome
    {
        $found = $this->openedProof($request);

        return $found instanceof ProofOutcome ? $found : ProofOutcome::waiting($found[0]);
    }

    /**
     * Give the proof with the link this browser opened, using it up.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @return ProofOutcome Given, back to the client, also for a second press of the link within seconds,
     *                      which gives nothing again (R96); `secondFactorNeeded`, on to the step, for a
     *                      person who has a second factor; `linkNotWorking`, the link left unused, for a
     *                      proof that also asks the password in use ({@see linkProves()}); otherwise as
     *                      {@see opened()} refuses.
     */
    public function byLink(Request $request): ProofOutcome
    {
        $found = $this->openedProof($request);
        if ($found instanceof ProofOutcome) {
            return $this->pressedAgain($request) ?? $found;
        }
        [$proof, $link, $browser] = $found;
        if (! $this->linkProves($proof)) {
            return ProofOutcome::onTo(self::passwordInUseAsked(), SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $step = $this->secondFactor->forProof($proof);
        if ($step !== null) {
            return ProofOutcome::onTo(self::secondFactorNeeded(), $step);
        }
        $session = $request->session();
        $given = $this->database->transaction(fn (): FreshProof|Refusal|null => $this->links->claim($link, $session) ? $this->proofs->give($proof, $browser, SignInFactor::EmailedLink) : null);
        OpenedLink::forget($session);
        if ($given instanceof FreshProof) {
            return $this->givenIn($request, $given);
        }

        return $this->pressedAgain($request) ?? ProofOutcome::onTo(self::linkNotWorking(), SignInPagesAddresses::LINK_NOT_WORKING);
    }

    /**
     * The answer to a press of a proof this browser's sign-in session was given moments ago with a
     * password or a second factor: given, where the first went; null when there was no such press (R128).
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  string  $proofId  The proof's id.
     */
    private function pressedBefore(Request $request, string $proofId): ?ProofOutcome
    {
        $browser = $this->signIns->current();
        $for = $browser === null ? null : $browser->public_id.'|'.$proofId;
        if ($for === null || ! SecondPress::pressed($request->session(), self::STEP, $for, $this->now())) {
            return null;
        }
        $pressed = FreshProof::query()->where('public_id', $proofId)->whereNotNull('given_at')->first();

        return $pressed === null ? null : ProofOutcome::given($pressed, SecondPress::recall($request->session(), self::STEP, $for, $this->now()));
    }

    /**
     * A proof waiting to be given by this browser's own sign-in session, where it may be given, with the
     * person who gives it and that session; otherwise the outcome that says why not.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  string  $proofId  The proof's id.
     * @return ProofOutcome|array{0: FreshProof, 1: Person, 2: SignInSession}
     */
    private function awaiting(Request $request, string $proofId): ProofOutcome|array
    {
        $browser = $this->signIns->current();
        $proof = $browser === null ? null : $this->proofs->awaiting($proofId, $browser);
        $person = $proof === null || ! $this->givenHere($request, $proof) ? null : $this->accounts->ofProof($proof);
        if ($browser === null || $proof === null || $person === null) {
            return $this->notGiven($request, $proofId);
        }

        return [$proof, $person, $browser];
    }

    /**
     * Why a proof cannot be given by this browser: `signInNeeded` while it waits on another session than
     * the browser's, so the person signs in again there; otherwise not found.
     *
     * @param  Request  $request  The request.
     * @param  string  $proofId  The proof's id.
     */
    private function notGiven(Request $request, string $proofId): ProofOutcome
    {
        $proof = $this->proofs->waiting($proofId);
        if ($proof === null || ! $this->givenHere($request, $proof) || $proof->sign_in_session_id === $this->signIns->current()?->id) {
            return ProofOutcome::onTo(StandardRefusals::notFound(), SignInPagesAddresses::LINK_NOT_WORKING);
        }

        return ProofOutcome::onTo(self::signInNeeded(), self::toClient($proof, ['error' => RefusalCode::SignInNeeded->value]) ?? SignInPagesAddresses::LINK_NOT_WORKING);
    }

    /**
     * The proof the link this browser opened gives, with the link and the browser's session; otherwise
     * the outcome that says why not.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @return ProofOutcome|array{0: FreshProof, 1: SignInLink, 2: SignInSession}
     */
    private function openedProof(Request $request): ProofOutcome|array
    {
        $link = $this->links->openedIn($request->session(), LinkType::FreshProof);
        $proofId = $link === null ? null : $this->links->proofIdOf($link);
        if ($link === null || $proofId === null) {
            return ProofOutcome::onTo(self::linkNotWorking(), SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $found = $this->awaiting($request, $proofId);
        if ($found instanceof ProofOutcome) {
            $refusal = $found->answer instanceof Refusal && $found->answer->code === RefusalCode::SignInNeeded ? $found->answer : self::linkNotWorking();

            return ProofOutcome::onTo($refusal, SignInPagesAddresses::LINK_NOT_WORKING);
        }
        [$proof, $person, $browser] = $found;
        if ($person->id !== $link->person_id) {
            return ProofOutcome::onTo(self::linkNotWorking(), SignInPagesAddresses::LINK_NOT_WORKING);
        }

        return [$proof, $link, $browser];
    }

    /**
     * The proof a press of a proof's link this browser made moments ago gave, answered as the first
     * press was; null when there was no such press (R96).
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    private function pressedAgain(Request $request): ?ProofOutcome
    {
        $link = $this->links->recentPress($request->session(), LinkType::FreshProof);
        $proof = $link === null ? null : $this->links->givenProofOf($link);

        return $proof === null || ! $this->givenHere($request, $proof) ? null : ProofOutcome::given($proof, self::toClient($proof));
    }

    /**
     * A proof given by password or by link: on the server's pages the browser's session is given a new id
     * and a new forgery secret first, as at a sign-in (SEC-19). On a call through a first-party frontend
     * the handle is kept: the call carries the person's own token beside the key, so the handle alone
     * opens nothing, and a second press, or a call already on its way, that states the handle it was sent
     * with still finds the browser signed in (R96).
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  FreshProof  $proof  The proof given.
     */
    private function givenIn(Request $request, FreshProof $proof): ProofOutcome
    {
        if (! $this->isFirstParty($request)) {
            $request->session()->migrate(true);
            $request->session()->regenerateToken();
        }

        return ProofOutcome::given($proof, self::toClient($proof));
    }

    /**
     * Why the password in use does not let the proof go on; null when it is right.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  SecurityChange  $change  The change the proof is for.
     * @param  string  $passwordInUse  The password in use as typed; empty where none was sent.
     *
     * @throws \LogicException When a transaction is open, since a guess is counted outside any.
     */
    private function passwordInUseRefused(Request $request, SignInSession $session, SecurityChange $change, #[\SensitiveParameter] string $passwordInUse): ?Refusal
    {
        if ($passwordInUse === '') {
            return StandardRefusals::malformed([self::PASSWORD_IN_USE_FIELD => 'Type the password you use now, as well.'], 'This proof also asks the password in use, in passwordInUse, of a person who has one.');
        }
        $checked = $this->security->check($request, $session, $change, $passwordInUse);

        return $checked === PasswordCheck::Right ? null : $this->passwordRefused($request, $checked, self::PASSWORD_IN_USE_FIELD, $this->security->countedAs($session->signedInPerson()));
    }

    /**
     * The refusal for a password that did not prove the person, naming the field it was typed in.
     *
     * @param  Request  $request  The request.
     * @param  PasswordCheck  $checked  What the check answered: held, wrong or too short.
     * @param  string  $field  The field.
     * @param  string  $countedAs  What the guess was counted against.
     */
    private function passwordRefused(Request $request, PasswordCheck $checked, string $field, string $countedAs): Refusal
    {
        return match ($checked) {
            PasswordCheck::Held => $this->held($this->passwords->heldWords($request, $countedAs), $field),
            PasswordCheck::TooShort => new Refusal(RefusalCode::PasswordTooShort, PasswordProofs::TOO_SHORT, 'The password is right and shorter than the least length the account now asks (R99).', [$field => PasswordProofs::TOO_SHORT]),
            PasswordCheck::Wrong, PasswordCheck::Right => StandardRefusals::malformed([$field => self::WRONG_PASSWORD], 'The password is not the person\'s.'),
        };
    }

    /**
     * The refusal for a password while guesses at the person's are held.
     *
     * @param  string  $words  How long to wait, or that the day's ceiling is reached, for the person.
     * @param  string  $field  The field the password was typed in.
     */
    private function held(string $words, string $field): Refusal
    {
        return new Refusal(RefusalCode::OverLimit, $words, 'Guesses at this person\'s password are held for now (SEC-20).', [$field => $words]);
    }

    /**
     * Whether a proof may be given on this call: one asked with a return address anywhere, one asked
     * with none only on a call through a first-party frontend.
     *
     * @param  Request  $request  The request.
     * @param  FreshProof  $proof  The proof.
     */
    private function givenHere(Request $request, FreshProof $proof): bool
    {
        return $proof->return_address !== null || $this->isFirstParty($request);
    }

    /**
     * Whether the call came through a first-party frontend, whose step kept its address on the request.
     *
     * @param  Request  $request  The request.
     */
    private function isFirstParty(Request $request): bool
    {
        return $request->attributes->has(self::FIRST_PARTY_ORIGIN);
    }

    /**
     * Where a proof's link sent on this call lands: on the first-party frontend whose call it is, at its
     * path for a proof's link; null for the server's pages.
     *
     * @param  Request  $request  The request.
     */
    private function linkLanding(Request $request): ?string
    {
        $origin = $request->attributes->get(self::FIRST_PARTY_ORIGIN);

        return is_string($origin) ? SignInPagesAddresses::frontendLanding($origin, SignInPagesAddresses::FRONTEND_PROOF_LINK) : null;
    }

    /**
     * The client's address for a proof, with its state and anything else it is told; null for a proof
     * asked with no return address.
     *
     * @param  FreshProof  $proof  The proof.
     * @param  array<string, string>  $more  What else the address carries, such as an error.
     */
    private static function toClient(FreshProof $proof, array $more = []): ?string
    {
        $address = $proof->return_address;
        if ($address === null) {
            return null;
        }

        return $address.(str_contains($address, '?') ? '&' : '?').http_build_query(['state' => (string) $proof->state, ...$more]);
    }

    /**
     * The refusal for a person who has a second factor and proves with something else.
     */
    private static function secondFactorNeeded(): Refusal
    {
        return new Refusal(RefusalCode::SecondFactorNeeded, 'Please confirm it is you with your second factor.', 'A person with a second factor set up gives a fresh proof with it (SEC-59).');
    }

    /**
     * The refusal for a browser not signed in to the session a proof waits on.
     */
    private static function signInNeeded(): Refusal
    {
        return new Refusal(RefusalCode::SignInNeeded, 'Sign in again in this browser to confirm it is you.', 'The proof waits on a sign-in session this browser is not signed in to (R91).');
    }

    /**
     * The refusal of a link for a proof that also asks the password in use.
     */
    private static function passwordInUseAsked(): Refusal
    {
        return new Refusal(RefusalCode::LinkNotWorking, 'This change asks for the password you use now. Confirm it with your password, not a link.', 'A proof for a change of one\'s own password or sign-in address, by a person who has a password, is given only with the password in use, never by an emailed link (SEC-59).');
    }

    /**
     * The refusal for a link that cannot be used.
     */
    private static function linkNotWorking(): Refusal
    {
        return new Refusal(RefusalCode::LinkNotWorking, 'That link does not work. It may have been used already or run out.', 'The link is used, has run out, or is not for this browser (SEC-20, R91).');
    }

    /**
     * The time now.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
