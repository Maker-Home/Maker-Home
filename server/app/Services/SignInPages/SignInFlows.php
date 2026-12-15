<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\FrontendSignIn\FrontendSignInState;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignInPages\LinkType;
use App\Enums\SignInPages\PasswordCheck;
use App\Models\People\Person;
use App\Models\SignInPages\SignInLink;
use App\Services\RateLimits\SecurityEvents;
use App\Services\SecondFactor\PasskeySignIns;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\Api\AddressDetails;
use App\Support\Api\RefusalResponse;
use App\Support\FirstParty\FirstPartyLanding;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\SecondFactorPages\KeptInBrowser;
use App\Support\SecondFactorPages\StepRefused;
use App\Support\SignInPages\LinkActOutcome;
use App\Support\SignInPages\LinkDetails;
use App\Support\SignInPages\LinkOpened;
use App\Support\SignInPages\LinkPresses;
use App\Support\SignInPages\OpenedLink;
use App\Support\SignInPages\SampleAdmin;
use App\Support\SignInPages\SignInInProgress;
use App\Support\SignInPages\SignInOutcome;
use App\Support\SignInPages\SignInPagesUrls;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * The flows of signing in with a password and of the links of the sign-in pages (docs/design.md API-13,
 * SEC-2, SEC-14, SEC-16, SEC-20, SEC-32, SEC-63, MEM-21, R96, R99, R141, R270): each rule written once,
 * for the server's pages and for the operations by which a first-party frontend passes on what a person
 * typed or pressed. A page redirects
 * to the address an outcome carries; an operation answers its state. No controller holds a rule.
 *
 * A password is counted, slowed and checked by {@see PasswordChecks}, with the same work whether or not
 * the address is on file, and a refusal never says which part was wrong. A right password shorter than
 * the account now asks signs nobody in (R99). A link asked is answered at once, the same for every
 * address, and whether one goes is the worker's to decide. Opening a link never acts: it is kept in the
 * browser's session by its public id, and a press uses it up and goes on from the factor it proved in one
 * transaction, so a link signs in once. Each opening has an id of its own; a press that names one, as a
 * first-party frontend's does, acts only on that opening, so a link opened in the browser after the page
 * was drawn is never pressed in its place (S-13). A link that sets a password, for a person who has a second
 * factor, changes nothing until that factor is given in the same browser for that link (SEC-2, R141).
 * A temporary password an admin set signs nobody in: it opens, in the browser, a link of its own that
 * sets a new password, as a reset link does, and the person goes on from there (SEC-69).
 * A passkey alone signs a person in too (SEC-70): its challenge is begun for nobody and kept in the
 * browser's session for its one answer, and the answer is counted by its source before it is checked, as
 * a wrong password is, and refused in the same one way, never saying which part was wrong. A right answer
 * signs the browser in whole, with the passkey recorded as the way, and asks no second factor after it.
 * A second press from the same browser moments later, after the first or crossing it, is signed in to
 * the session the first started and goes where the first went (R96); the flow, and never a controller,
 * notes the session and the address for it.
 *
 * A link that acts and signs nobody in, one that confirms a new sign-in address, undoes a change of it,
 * or confirms an address for messages, is pressed the same way: the opening checked, its service run,
 * the link forgotten, and the press answered with the page that says it is done, as is a second press
 * moments later. The undo and the address for messages name nobody, so what they say before the press is
 * read from the opened link alone, and their person is checked at the press (R242).
 *
 * Where a call came through a first-party frontend's key and the browser is not known to the address
 * typed, it is held to the key's own numbers as well ({@see KeyAttemptLimits}), which refuse only a call
 * from a connection address new to the key; and a link asked through one is counted by its targets here
 * ({@see SignInLinkLimits}), its source having been counted by the API layer, and counted by the key only
 * once the address's own numbers let it go. Past the key's number of links, a call the key's count
 * refuses still gets the address's last way in, one link an interval (R296). A call of the server's pages
 * names no key: their middleware counted its link's targets, and nothing more is counted. A flow keeps no
 * state and is not a singleton.
 *
 * While a challenge plugin is on, a password, a request for a link and a new password from a caller who
 * is nobody are sent with a passing answer to the challenge of signing in, judged here before anything
 * else, once for a page and an operation alike ({@see SignInChallenges}); a press of a link answered as
 * the first was is not asked again.
 */
final readonly class SignInFlows
{
    /** What a wrong address or password is told: never which. */
    public const string WRONG = 'That address and password do not go together. Check both, or ask for a sign-in link.';

    /** What a link that does not work is told, whether it was never given, has been used or has run out. */
    public const string LINK_NOT_WORKING = 'This link does not work: it has been used, it has expired, or it was never one of ours. Ask for a new one.';

    /** What a passkey that does not sign anyone in is told: never why. */
    public const string PASSKEY_REFUSED = 'That passkey did not sign you in. Try again, or sign in with your email address.';

    /** The name a sign-in's passkey challenge is kept under in the browser's session. */
    public const string PASSKEY_CEREMONY = 'passkeySignIn';

    /** The name a passkey's answers are counted under by their source. */
    private const string PASSKEY_WAY = 'passkey';

    /** What a press of a link is told when another link was opened in the browser since its page was drawn. */
    public const string ANOTHER_LINK_OPENED = 'Another emailed link was opened in this browser since this page was shown, so nothing was done. Look at whose link is open now before you continue.';

    /**
     * @param  SignInAccounts  $accounts  Who an address or a link names, as a person who may sign in.
     * @param  PasswordChecks  $passwordChecks  Checks a password, counting and slowing guesses at one address.
     * @param  WrongPasswords  $wrongPasswords  How long a held password waits.
     * @param  SignIns  $signIns  Signs the browser in.
     * @param  LinkAsks  $asks  Asks for a link.
     * @param  SampleAdmin  $sampleAdmin  The short name a developer's machine takes for its sample admin.
     * @param  DevelopmentSignIns  $development  Whether a sign-in by password is a development sign-in here.
     * @param  KnownBrowsers  $known  Whether the browser has signed in with an address before.
     * @param  KeyAttemptLimits  $keyLimits  The numbers a frontend's key is held to.
     * @param  SignInLinkLimits  $linkLimits  The counts by target of a link asked through a key.
     * @param  SignInLinks  $links  The links.
     * @param  SignInAddressRepository  $signInAddresses  The address a link's page names.
     * @param  Passwords  $passwords  What a password must be.
     * @param  PasswordChanges  $changes  Sets a password.
     * @param  SecondFactorStep  $secondFactor  The step after the first factor.
     * @param  ConnectionResolverInterface  $connections  The one transaction of a press. Its default connection is asked at each call.
     * @param  ClockInterface  $clock  When a link was proven.
     * @param  PublicIdGenerator  $ids  The id of each opening of a link.
     * @param  SecondFactorService  $factors  Whether a person has a second factor, read again under their lock.
     * @param  SignInAddressRequests  $addressRequests  Confirms a new sign-in address.
     * @param  SignInAddressUndos  $undos  Undoes a change of it.
     * @param  MessageAddressConfirmations  $messageAddresses  Confirms an address for messages.
     * @param  PasskeySignIns  $passkeys  The challenge of a sign-in by a passkey alone, and the check of its answer.
     * @param  SecurityEvents  $events  Counts a refused passkey against the caller's address, as a wrong password is.
     * @param  SignInChallenges  $challenges  The challenge a caller who is nobody answers first.
     */
    public function __construct(
        private SignInAccounts $accounts,
        private PasswordChecks $passwordChecks,
        private WrongPasswords $wrongPasswords,
        private SignIns $signIns,
        private LinkAsks $asks,
        private SampleAdmin $sampleAdmin,
        private DevelopmentSignIns $development,
        private KnownBrowsers $known,
        private KeyAttemptLimits $keyLimits,
        private SignInLinkLimits $linkLimits,
        private SignInLinks $links,
        private SignInAddressRepository $signInAddresses,
        private Passwords $passwords,
        private PasswordChanges $changes,
        private SecondFactorStep $secondFactor,
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private PublicIdGenerator $ids,
        private SecondFactorService $factors,
        private SignInAddressRequests $addressRequests,
        private SignInAddressUndos $undos,
        private MessageAddressConfirmations $messageAddresses,
        private PasskeySignIns $passkeys,
        private SecurityEvents $events,
        private SignInChallenges $challenges,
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
     * @param  ?string  $challengeAnswer  The answer to the challenge of signing in, as sent; null for none.
     * @return SignInOutcome|Refusal|RefusalResponse Signed in, or the second factor next, or for a temporary password
     *                                               that stands, a new password next, from the link it opened; a refusal with code
     *                                               `signInRefused` for an address and a password that do not go together, the same for an
     *                                               address on file and one that is not; `passwordTooShort` for a right password shorter than
     *                                               the account now asks; `overLimit` while a wait after wrong passwords runs or past the day's
     *                                               ceiling for the address, with the words that say so and the seconds to wait where there are
     *                                               some, or past a frontend's key's number. Each names the field `password`.
     *                                               Where the challenge is asked, `challengeNeeded` without a passing answer,
     *                                               or `unavailable` where it cannot be judged, with the password not checked.
     *
     * @throws \LogicException When a transaction is open.
     */
    public function byPassword(Request $request, string $typed, #[\SensitiveParameter] string $password, #[\SensitiveParameter] ?string $challengeAnswer): SignInOutcome|Refusal|RefusalResponse
    {
        $unchallenged = $this->challenges->check($request, $challengeAnswer);
        if ($unchallenged !== null) {
            return $unchallenged;
        }
        $address = $this->addressOf($typed);
        $person = $this->accounts->byAddress($address);
        if ($this->keyLimits->keyOf($request) !== null && ! $this->known->hasSignedInAs($request, $address)) {
            $over = $this->keyLimits->passwordCheck($request);
            if ($over !== null) {
                return $over;
            }
        }
        $checked = $this->passwordChecks->check($request, $person, $address, $password, takesTemporary: true);
        if ($checked === PasswordCheck::Held) {
            return $this->held($request, $address);
        }
        if ($person === null || $checked === PasswordCheck::Wrong) {
            return new Refusal(RefusalCode::SignInRefused, self::WRONG, 'The address and the password do not go together.', ['password' => self::WRONG]);
        }
        if ($checked === PasswordCheck::Temporary) {
            return $this->toNewPassword($request, $person);
        }
        if ($checked === PasswordCheck::TooShort) {
            return new Refusal(RefusalCode::PasswordTooShort, PasswordChecks::TOO_SHORT, 'The password is shorter than the account now asks; a reset link sets a new one.', ['password' => PasswordChecks::TOO_SHORT]);
        }
        if ($this->development->standsInForSecondFactor()) {
            return $this->signIns->developmentSignIn($request, $person);
        }

        return $this->signIns->firstFactor($request, $person, SignInFactor::Password);
    }

    /**
     * Begin a sign-in by a passkey alone: its challenge kept in the browser's session for its one answer,
     * in place of one begun before, and its options for the browser's passkey call.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @return array<array-key, mixed> The challenge's options for the browser.
     */
    public function beginPasskey(Request $request): array
    {
        $ceremony = $this->passkeys->begin();
        KeptInBrowser::keepCeremony($request->session(), self::PASSKEY_CEREMONY, $ceremony->kept);

        return $ceremony->forBrowser;
    }

    /**
     * Sign in with a passkey alone, answering the challenge {@see beginPasskey()} kept in the browser's
     * session, which is taken out for this one answer. Run outside any transaction, as the count asks.
     *
     * The answer is counted by its source before it is checked, as a wrong password is, and held unchecked
     * while a wait after wrong ones runs; where the call came through a first-party frontend's key, it is
     * held to the key's number of password checks a minute as well, as a password from a browser not known
     * to the address is. A right answer, from a person who may sign in and still holds the passkey, read
     * again under their lock, starts the browser's sign-in session with the passkey as its way, which stands
     * for both factors, signs the browser in and goes on where it was on its way; no second factor is asked.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  string  $answer  The browser's public-key credential, as JSON.
     * @return SignInOutcome|Refusal|RefusalResponse Signed in; a refusal with code `signInRefused` for any answer that does
     *                                               not sign anyone in, the same for each reason; `overLimit` while a wait after
     *                                               wrong answers runs, with the seconds to wait, or past a frontend's key's number.
     *                                               Each names the field `passkey`.
     *
     * @throws \LogicException When a transaction is open.
     * @throws \RuntimeException When a change of the person's factors holds their lock past the wait.
     */
    public function byPasskey(Request $request, #[\SensitiveParameter] string $answer): SignInOutcome|Refusal|RefusalResponse
    {
        $kept = KeptInBrowser::takeCeremony($request->session(), self::PASSKEY_CEREMONY);
        if ($this->keyLimits->keyOf($request) !== null) {
            $over = $this->keyLimits->passwordCheck($request);
            if ($over !== null) {
                return $over;
            }
        }
        if (! $this->wrongPasswords->guessFromSource($request, self::PASSKEY_WAY)) {
            $seconds = $this->wrongPasswords->secondsLeftFromSource($request, self::PASSKEY_WAY);
            $words = 'Too many tries with a passkey from here. Wait '.$seconds.($seconds === 1 ? ' second' : ' seconds').', then try again.';

            return new RefusalResponse(
                new Refusal(RefusalCode::OverLimit, $words, 'The passkey was not checked: too many wrong answers from this source.', ['passkey' => $words]),
                ['Retry-After' => (string) $seconds],
            );
        }
        $passkey = $this->passkeys->check($kept, $answer);
        $person = $passkey === null ? null : $this->accounts->byKey($passkey->person_id);
        if ($passkey === null || $person === null) {
            return $this->passkeyRefused($request);
        }
        SignInInProgress::forget($request->session());
        $started = $this->connections->connection()->transaction(function () use ($request, $person, $passkey): bool {
            $this->factors->lockFor($person);
            if (! $this->factors->holdsPasskey($passkey)) {
                return false;
            }
            $this->signIns->startWith($request, $person, SignInFactor::PasskeyOrSecurityKey);

            return true;
        });
        if (! $started) {
            return $this->passkeyRefused($request);
        }
        $this->wrongPasswords->wasRightFromSource($request, self::PASSKEY_WAY);

        return new SignInOutcome(FrontendSignInState::SignedIn, $this->signIns->returnUrl($request));
    }

    /**
     * The refusal of a passkey that signs nobody in, the same for each reason, counted as a wrong password
     * is against the caller's address (SEC-28), which the report of security events reads.
     *
     * @param  Request  $request  The request, for the caller's address.
     */
    private function passkeyRefused(Request $request): Refusal
    {
        $this->events->countRefusal(SecurityEventType::WrongPassword, AddressDetails::of($request)->callerAddress());

        return new Refusal(RefusalCode::SignInRefused, self::PASSKEY_REFUSED, 'The passkey did not sign anyone in.', ['passkey' => self::PASSKEY_REFUSED]);
    }

    /**
     * Ask for a sign-in link or a link that sets a new password, for an address typed: the job that
     * decides whether one goes is pushed, the same for every address.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  string  $address  The address typed.
     * @param  LinkType  $type  {@see LinkType::SignIn} or {@see LinkType::Reset}.
     * @param  ?string  $askedFrom  The origin of the first-party frontend it was asked from, through its
     *                              call or by sending the browser to the server's pages, where the link
     *                              lands ({@see LinkLandings}); null for none.
     * @param  ?string  $challengeAnswer  The answer to the challenge of signing in, as sent; null for none.
     * @return true|Refusal|RefusalResponse True once asked; where the challenge is asked, a refusal with code
     *                                      `challengeNeeded` without a passing answer, or `unavailable` where it cannot be judged, with
     *                                      nothing asked; a refusal with code `overLimit` and the seconds to wait
     *                                      for a call through a key past one of its link's numbers by target, or past the key's own
     *                                      number from a connection address new to the key once the address's last way in has gone
     *                                      this interval, the same for an address on file and one that is not. A call of the server's
     *                                      pages is never refused here.
     */
    public function askLink(Request $request, string $address, LinkType $type, ?string $askedFrom, #[\SensitiveParameter] ?string $challengeAnswer): true|Refusal|RefusalResponse
    {
        $unchallenged = $this->challenges->check($request, $challengeAnswer);
        if ($unchallenged !== null) {
            return $unchallenged;
        }
        if ($this->keyLimits->keyOf($request) !== null) {
            $known = $this->known->hasSignedInAs($request, $address);
            $pastKey = $known ? null : $this->keyLimits->linkRequest($request);
            $over = $pastKey === null ? $this->linkLimits->byTarget($request, $address) : $this->linkLimits->byLastWayPastKey($address);
            if ($over !== null) {
                if (! $known && $pastKey === null) {
                    $this->keyLimits->giveBackLinkRequest($request);
                }

                return $over;
            }
        }
        $this->asks->ask($request, $address, $type, $askedFrom);

        return true;
    }

    /**
     * Open a link: while it still works, it is kept in the browser's session by its public id, with a new
     * id for this opening in place of any before, and nothing else is done.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  string  $secret  The link's secret, as its address carried it.
     * @param  LinkType  ...$types  The types the caller opens; none, for every type.
     * @return LinkOpened|Refusal The link's type, its page and the opening's id; a refusal with code `linkNotWorking` for a
     *                            link that was never given, has been used, has run out, or is of another type, the same for
     *                            each, and then any link the session kept is forgotten.
     */
    public function openLink(Request $request, #[\SensitiveParameter] string $secret, LinkType ...$types): LinkOpened|Refusal
    {
        $link = $this->links->opened($secret);
        if ($link === null || ($types !== [] && ! in_array($link->type, $types, true))) {
            OpenedLink::forget($request->session());

            return self::linkNotWorking();
        }
        $openingId = $this->ids->next()->value;
        OpenedLink::keep($request->session(), $link->public_id, $openingId);

        return new LinkOpened($link->type, match ($link->type) {
            LinkType::SignIn => SignInPagesUrls::EMAILED_LINK,
            LinkType::SetUp, LinkType::Reset, LinkType::TemporaryPassword => SignInPagesUrls::NEW_PASSWORD,
            LinkType::Reauthentication => SignInPagesUrls::REAUTHENTICATION_LINK,
            LinkType::SignInAddress => SignInPagesUrls::CONFIRM_ADDRESS,
            LinkType::SecurityReauthentication => SignInPagesUrls::SECURITY_LINK,
            LinkType::UndoSignInAddress => SignInPagesUrls::UNDO_ADDRESS,
            LinkType::MessageAddress => SignInPagesUrls::CONFIRM_MESSAGE_ADDRESS,
        }, $openingId);
    }

    /**
     * What the link the browser opened says before it is pressed, while it still works and names a
     * person who may sign in. Nothing is changed.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  LinkType  ...$types  The types the caller takes.
     * @return LinkDetails|Refusal A refusal with code `linkNotWorking` when no such link is open in the
     *                             browser, or, for a link that names its person, that person may no longer
     *                             sign in.
     */
    public function getOpenedDetails(Request $request, LinkType ...$types): LinkDetails|Refusal
    {
        $link = $this->links->openedIn($request->session(), ...$types);
        if ($link === null) {
            return self::linkNotWorking();
        }
        if (in_array($link->type, [LinkType::UndoSignInAddress, LinkType::MessageAddress], true)) {
            return new LinkDetails($link->type, null, null, null, null, null, null, $link->type === LinkType::MessageAddress ? $link->new_address : null);
        }
        $person = $this->accounts->byKey($link->person_id);
        if ($person === null) {
            return self::linkNotWorking();
        }
        $current = $this->signIns->current();
        // A confirming link goes to an address that may have been mistyped: its holder is told the person's
        // name and the new address, and never the address the person signs in with now.
        $confirmsAddress = $link->type === LinkType::SignInAddress;

        return new LinkDetails(
            $link->type,
            $person->display_name,
            $confirmsAddress ? null : $this->signInAddresses->findForPerson($person)?->value,
            ! $confirmsAddress && $current !== null && $current->person_id !== $person->id ? $current->signedInPerson()->display_name : null,
            $this->passwords->minPasswordLength($person),
            $this->passwords->suggestedPasswordLength($person),
            self::setsPassword($link) ? $this->secondFactor->getLinkStep($link) : null,
            $confirmsAddress ? $link->new_address : null,
            $confirmsAddress && $this->signInAddresses->isMessageEmailFollowing($person),
        );
    }

    /**
     * Confirm the new sign-in address of the link the browser opened, from that address: the change is
     * made, and the undo's link sent to the old address once it is (MEM-21). It signs nobody in. A change
     * to an address another person signs in with is answered as one that was made. Run outside any
     * transaction.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  ?string  $openingId  The opening the press is for; null for a press of the server's pages.
     * @param  ?string  $statedOrigin  The origin of the first-party frontend whose call confirms it, where
     *                                 the undo's link lands ({@see FirstPartyLanding}); null
     *                                 for the server's pages.
     * @return LinkActOutcome|Refusal Done, or the same press again moments later; a refusal with code
     *                                `anotherLinkOpened`, with nothing changed, as {@see pressLink()} says;
     *                                `linkNotWorking` when no such link works in this browser, or the change
     *                                cannot be made any more.
     */
    public function confirmSignInAddress(Request $request, ?string $openingId, ?string $statedOrigin): LinkActOutcome|Refusal
    {
        return $this->act($request, $openingId, LinkType::SignInAddress, SignInPagesUrls::ADDRESS_CONFIRMED,
            fn (SignInLink $link, Session $session): bool => $this->addressRequests->confirm($link, $session, $statedOrigin));
    }

    /**
     * Undo the change of sign-in address the undo's link the browser opened names: the old address back,
     * every sign-in session of the person ended (MEM-21). It signs nobody in. Run outside any transaction.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  ?string  $openingId  The opening the press is for; null for a press of the server's pages.
     * @return LinkActOutcome|Refusal Done, or the same press again moments later; a refusal with code
     *                                `anotherLinkOpened`, with nothing changed; `linkNotWorking` when no such
     *                                link works in this browser, its person may no longer sign in, or the
     *                                change can no longer be undone.
     */
    public function undoSignInAddress(Request $request, ?string $openingId): LinkActOutcome|Refusal
    {
        return $this->act($request, $openingId, LinkType::UndoSignInAddress, SignInPagesUrls::ADDRESS_UNDONE,
            fn (SignInLink $link, Session $session): bool => $this->undos->undo($link, $session));
    }

    /**
     * Confirm the address for messages the link the browser opened names (SEC-14). It signs nobody in.
     * Run outside any transaction.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  ?string  $openingId  The opening the press is for; null for a press of the server's pages.
     * @return LinkActOutcome|Refusal Done, or the same press again moments later; a refusal with code
     *                                `anotherLinkOpened`, with nothing changed; `linkNotWorking` when no such
     *                                link works in this browser, its person may no longer sign in, or the
     *                                address changed since it was sent.
     */
    public function confirmMessageAddress(Request $request, ?string $openingId): LinkActOutcome|Refusal
    {
        return $this->act($request, $openingId, LinkType::MessageAddress, SignInPagesUrls::MESSAGE_ADDRESS_CONFIRMED,
            fn (SignInLink $link, Session $session): bool => $this->messageAddresses->confirm($link, $session));
    }

    /**
     * Press the sign-in link the browser opened: it is used up, and the sign-in goes on from the factor it
     * proved, in one transaction. A second press from the same browser moments later is answered as the
     * first. Run outside any transaction.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  ?string  $openingId  The opening the press is for, as opening the link answered it; null for a
     *                              press of the server's pages, which names none.
     * @return SignInOutcome|Refusal Signed in, or the second factor next; a refusal with code
     *                               `anotherLinkOpened`, with nothing changed, when the press names an opening and another link was
     *                               opened in this browser since; `linkNotWorking` when no sign-in link works in this browser and
     *                               none was pressed in it moments ago, or its person may no longer sign in.
     */
    public function pressLink(Request $request, ?string $openingId = null): SignInOutcome|Refusal
    {
        LinkPresses::takeStated($request);
        $session = $request->session();
        $replaced = $this->replacedOpening($request, $openingId);
        if ($replaced !== null) {
            return $replaced;
        }
        $link = $this->links->openedIn($session, LinkType::SignIn);
        $person = $link === null ? null : $this->accounts->byKey($link->person_id);
        if ($link === null || $person === null) {
            return $this->pressedAgain($request, null, LinkType::SignIn) ?? self::linkNotWorking();
        }
        $outcome = $this->connections->connection()->transaction(function () use ($link, $person, $request): ?SignInOutcome {
            if (! $this->links->claim($link, $request->session())) {
                return null;
            }
            $outcome = $this->signIns->firstFactor($request, $person, SignInFactor::EmailedLink);
            $this->noteStarted($request, $link, $person, $outcome);

            return $outcome;
        });
        OpenedLink::forget($session);

        return $outcome ?? $this->pressedAgain($request, null, LinkType::SignIn) ?? self::linkNotWorking();
    }

    /**
     * Set a new password from the set-up or reset link the browser opened: the link is used up, the
     * password set, every other browser's sign-in session of the person ended, and the browser signed in,
     * in one transaction; with the emailed link alone for a person who has no second factor, and with the
     * link and the second factor given for it for one who has. A set-up link that was emailed confirms, in
     * that transaction, the address it was sent to, while that is still the person's sign-in address; one
     * sent nowhere confirms nothing (MEM-4). Until that factor is given nothing is
     * changed and the link stays unused: whether the person has one is read again under their lock in the
     * press's transaction, so a factor set up meanwhile is asked for, with nothing changed (R141). A second press moments later sets nothing again and is answered
     * as the first. Run outside any transaction.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  string  $password  The new password.
     * @param  ?string  $openingId  The opening the press is for, as opening the link answered it; null for a
     *                              press of the server's pages, which names none.
     * @param  ?string  $challengeAnswer  The answer to the challenge of signing in, as sent; null for none.
     * @return SignInOutcome|Refusal Signed in, with the set-up of a second factor next for a role holder
     *                               signed in from a set-up link who has none; the second factor next, given for the link, with
     *                               nothing changed. A refusal with code `anotherLinkOpened`, with nothing changed, when the press
     *                               names an opening and another link was opened in this browser since; `invalidArgument` naming
     *                               `password` for one the account does not take; `linkNotWorking` when no such link works in this
     *                               browser and none was pressed in it moments ago, its person may no longer sign in, or the step
     *                               refused to finish. Where the challenge is asked, a link that still works sets nothing
     *                               without a passing answer: `challengeNeeded`, or `unavailable` where it cannot be judged.
     *
     * @throws \RuntimeException When a change of the person's factors holds their lock past the wait.
     */
    public function setPassword(Request $request, #[\SensitiveParameter] string $password, ?string $openingId, #[\SensitiveParameter] ?string $challengeAnswer): SignInOutcome|Refusal
    {
        LinkPresses::takeStated($request);
        $session = $request->session();
        $replaced = $this->replacedOpening($request, $openingId);
        if ($replaced !== null) {
            return $replaced;
        }
        $link = $this->links->openedIn($session, ...LinkType::SETS_PASSWORD);
        $person = $link === null ? null : $this->accounts->byKey($link->person_id);
        if ($link === null || $person === null) {
            return $this->pressedAgain($request, $password, ...LinkType::SETS_PASSWORD) ?? self::linkNotWorking();
        }
        $unchallenged = $this->challenges->check($request, $challengeAnswer);
        if ($unchallenged !== null) {
            return $unchallenged;
        }
        $refusal = $this->passwords->refusalOf($person, $password);
        if ($refusal !== null) {
            return new Refusal(RefusalCode::InvalidArgument, $refusal, 'The password is not one the account takes.', ['password' => $refusal]);
        }
        $step = $this->secondFactor->getLinkStep($link);
        if ($step !== null) {
            return new SignInOutcome(FrontendSignInState::SecondFactorNeeded, $step);
        }
        $secondFactor = $this->secondFactor->pullLinkReauthentication($link);
        $factorSetUpMeanwhile = false;
        try {
            $outcome = $this->connections->connection()->transaction(function () use ($link, $person, $password, $request, $secondFactor, &$factorSetUpMeanwhile): ?SignInOutcome {
                if ($secondFactor === null && ! $this->development->standsInForSecondFactor()) {
                    $this->factors->lockFor($person);
                    if ($this->factors->isSetUp($person)) {
                        $factorSetUpMeanwhile = true;

                        throw new StepRefused(self::linkNotWorking());
                    }
                }
                if (! $this->links->claim($link, $request->session())) {
                    return null;
                }
                if ($link->type === LinkType::SetUp && $link->new_address !== null) {
                    $this->signInAddresses->confirm($person, $link->new_address);
                }
                $this->changes->change($person, $password, null, $request);
                $firstFactor = self::firstFactorOf($link);
                $outcome = $secondFactor === null ? $this->signIns->firstFactor($request, $person, $firstFactor) : $this->signInWithBoth($request, $person, $firstFactor, $secondFactor);
                $outcome = $this->onward($link, $person, $outcome);
                $this->noteStarted($request, $link, $person, $outcome);

                return $outcome;
            });
        } catch (StepRefused) {
            $outcome = null;
        }
        $step = $factorSetUpMeanwhile ? $this->secondFactor->getLinkStep($link) : null;
        if ($step !== null) {
            return new SignInOutcome(FrontendSignInState::SecondFactorNeeded, $step);
        }
        OpenedLink::forget($session);

        return $outcome ?? $this->pressedAgain($request, $password, ...LinkType::SETS_PASSWORD) ?? self::linkNotWorking();
    }

    /**
     * Press a link that acts and signs nobody in: the opening checked, the press made by its service and
     * the link forgotten. A press that finds no link it can use, or whose service did nothing, is the same
     * press again where this browser pressed such a link moments ago, after this press or crossing it (R96).
     *
     * @param  Request  $request  The press, with the browser's session.
     * @param  ?string  $openingId  The opening the press names; null for none.
     * @param  LinkType  $type  The type of link it presses.
     * @param  string  $done  The page that says it is done.
     * @param  \Closure(SignInLink, Session): bool  $press  The service's press, true once it acted.
     */
    private function act(Request $request, ?string $openingId, LinkType $type, string $done, \Closure $press): LinkActOutcome|Refusal
    {
        LinkPresses::takeStated($request);
        $session = $request->session();
        $replaced = $this->replacedOpening($request, $openingId);
        if ($replaced !== null) {
            return $replaced;
        }
        $link = $this->links->openedIn($session, $type);
        $acted = $link !== null && $press($link, $session);
        if ($link !== null) {
            OpenedLink::forget($session);
        }

        return $acted || $this->links->recentPress($session, $type) !== null ? new LinkActOutcome($done) : self::linkNotWorking();
    }

    /**
     * The refusal of a link that does not work, the same for each reason.
     */
    public static function linkNotWorking(): Refusal
    {
        return new Refusal(RefusalCode::LinkNotWorking, self::LINK_NOT_WORKING, 'The link has been used, has run out, was never given, or is not open in this browser.');
    }

    /**
     * The refusal of a press that names an opening the browser no longer holds, another link having been
     * opened in it since; null where the press names none, or the one held, or the browser holds no
     * opening, as after the press it repeats.
     *
     * @param  Request  $request  The press, with the browser's session.
     * @param  ?string  $openingId  The opening the press names.
     */
    private function replacedOpening(Request $request, ?string $openingId): ?Refusal
    {
        $held = OpenedLink::openingOf($request->session());
        if ($openingId === null || $held === null || hash_equals($held, $openingId)) {
            return null;
        }

        return new Refusal(RefusalCode::AnotherLinkOpened, self::ANOTHER_LINK_OPENED, 'The openingId names an opening this browser replaced by opening another link since; nothing was changed.');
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
        $words = $this->passwordChecks->heldWords($request, $address);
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
     * null when there was no such press (R96). A second press of a link that set a password is the same
     * press only where it carries the password the first set: its password is checked as a guess at the
     * person's, counted before it is checked, and any other ends the note, so the old handle with another
     * answer signs nobody in (SEC-2, R128).
     *
     * @param  Request  $request  The press.
     * @param  ?string  $password  The password the press carries, for a link that sets one; null for a sign-in link.
     * @param  LinkType  ...$types  The types the press takes.
     *
     * @throws \LogicException When a transaction is open and a password is to be checked.
     */
    private function pressedAgain(Request $request, #[\SensitiveParameter] ?string $password, LinkType ...$types): ?SignInOutcome
    {
        $link = $this->links->recentPress($request->session(), ...$types);
        if ($link === null) {
            return null;
        }
        $person = null;
        if (self::setsPassword($link)) {
            $person = $this->accounts->byKey($link->person_id);
            if ($person === null || ! $this->samePasswordSet($request, $link, $person, $password)) {
                return null;
            }
        }
        if ($this->signIns->signInAgain($request, $link->started_sign_in_session_id)) {
            $next = $link->went_to;
            if ($next === null) {
                $next = $this->signIns->returnUrl($request);
                if ($person !== null) {
                    $next = $this->onwardUrl($link, $person, $next);
                }
            }

            return new SignInOutcome(FrontendSignInState::SignedIn, $next);
        }
        $inProgress = SignInInProgress::of($request->session());
        $step = $inProgress === null ? null : $this->secondFactor->getSignInStep($inProgress);

        return $step === null ? null : new SignInOutcome(FrontendSignInState::SecondFactorNeeded, $step);
    }

    /**
     * Whether a second press of a link that set a password carries the password the first press set: it
     * is checked against the person's as a guess, counted before it is checked. Where it is not, the note
     * that answers a second press is ended ({@see SignInLinks::endPressNote()}).
     *
     * @param  Request  $request  The press.
     * @param  SignInLink  $link  The link the first press used.
     * @param  Person  $person  Its person.
     * @param  ?string  $password  The password this press carries.
     *
     * @throws \LogicException When a transaction is open.
     */
    private function samePasswordSet(Request $request, SignInLink $link, Person $person, #[\SensitiveParameter] ?string $password): bool
    {
        $address = $this->signInAddresses->findForPerson($person)?->value;
        if ($password !== null && $address !== null && $this->passwordChecks->check($request, $person, $address, $password) === PasswordCheck::Right) {
            return true;
        }
        $this->links->endPressNote($link);

        return false;
    }

    /**
     * Sign the browser in with the link's first factor and the second factor given for the link.
     *
     * @param  Request  $request  The request.
     * @param  Person  $person  The person, who may sign in.
     * @param  SignInFactor  $firstFactor  What the link stands for ({@see firstFactorOf()}).
     * @param  SignInFactor  $secondFactor  The second factor given for the link.
     *
     * @throws StepRefused When the step refuses, as `noCredential`, a person who may no longer sign in:
     *                     the press's transaction rolls back, so no password is set and the link is left
     *                     unused.
     */
    private function signInWithBoth(Request $request, Person $person, SignInFactor $firstFactor, SignInFactor $secondFactor): SignInOutcome
    {
        $signIn = new SignInInProgress($person->publicId(), $firstFactor, CarbonImmutable::instance($this->clock->now())->utc());
        $session = $this->secondFactor->finishSignIn($signIn, $secondFactor, $this->signIns->deviceOf($request), AddressDetails::of($request)->callerAddress());
        if ($session instanceof Refusal) {
            throw new StepRefused($session);
        }
        $this->signIns->signIn($request, $session);

        return new SignInOutcome(FrontendSignInState::SignedIn, $this->signIns->returnUrl($request));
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
        return new SignInOutcome($outcome->state, $this->onwardUrl($link, $person, $outcome->next));
    }

    /**
     * The address a press goes on to once signed in ({@see onward()}).
     *
     * @param  SignInLink  $link  The link pressed.
     * @param  Person  $person  Its person.
     * @param  string  $next  Where the sign-in goes otherwise.
     */
    private function onwardUrl(SignInLink $link, Person $person, string $next): string
    {
        return $link->type === LinkType::SetUp && $next === SignInPagesUrls::SECURITY ? $this->secondFactor->getSetUpStep($person) ?? $next : $next;
    }

    /**
     * Whether a link sets a password: a set-up link or a reset link.
     *
     * @param  SignInLink  $link  The link.
     */
    private static function setsPassword(SignInLink $link): bool
    {
        return $link->type->setsPassword();
    }

    /**
     * The first factor a press of a link that sets a password signs in with: the password, for the link a
     * temporary password opened, since the person typed it (SEC-69, AUD-3); otherwise the emailed link.
     *
     * @param  SignInLink  $link  The link pressed.
     */
    private static function firstFactorOf(SignInLink $link): SignInFactor
    {
        return $link->type === LinkType::TemporaryPassword ? SignInFactor::Password : SignInFactor::EmailedLink;
    }

    /**
     * Go on from a temporary password that stands (SEC-69): it signs nobody in. A link of its own that sets a
     * new password is made for the person and opened in this browser, in place of any link opened before,
     * and the browser goes to the page that sets the new password, which asks the person's second factor
     * first where they have one. The link's secret is kept nowhere, so only this browser can use it. The
     * temporary password stands until the new password is set, so a press made twice, or a page left, is
     * mended by signing in with it again while it lasts.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  Person  $person  The person the temporary password is for, who may sign in.
     */
    private function toNewPassword(Request $request, Person $person): SignInOutcome
    {
        SignInInProgress::forget($request->session());
        $issued = $this->links->issue($person, LinkType::TemporaryPassword);
        OpenedLink::keep($request->session(), $issued->link->public_id, $this->ids->next()->value);

        return new SignInOutcome(FrontendSignInState::NewPasswordNeeded, SignInPagesUrls::NEW_PASSWORD);
    }
}
