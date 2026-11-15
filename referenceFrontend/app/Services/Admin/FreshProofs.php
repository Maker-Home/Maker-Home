<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\BeginFreshProofRequest;
use App\ApiClient\BegunFreshProof;
use App\ApiClient\FreshProof;
use App\ApiClient\GiveFreshProofRequest;
use App\ApiClient\GiveFreshProofRequestWay;
use App\ApiClient\GiveSecondFactorAgainRequest;
use App\ApiClient\Omitted;
use App\ApiClient\OperationProofs;
use App\ApiClient\ProofWay;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SecondFactorAgain;
use App\ApiClient\SecondFactorAgainState;
use App\Contracts\RandomSource;
use App\Http\Middleware\ConfirmAndResume;
use App\Services\Api\RefusalsForPeople;
use App\Services\ConfirmLink\ProofLinks;
use App\Services\SignIn\SessionSignInStore;
use App\Services\SignIn\SignedInSession;
use App\Services\SignIn\SignInFlow;
use App\Support\Admin\ConfirmDialog;
use App\Support\Admin\ConfirmOutcome;
use App\Support\Admin\Face;
use App\Support\Admin\PendingProof;
use App\Support\Admin\ProofKind;
use App\Support\Api\ShownRefusal;
use App\Support\ConfirmLink\LandingOutcome;
use App\Support\LocalPath;
use App\Support\Portal\PortalRefusals;
use App\Support\SecretFields;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Session\Store;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirming it is you, in one dialog asked once (docs/design.md SEC-59, SEC-21, D200), for the two
 * refusals a person answers: `freshProofNeeded`, a fresh proof for one operation and one record, and
 * `secondFactorNeeded`, the second factor again once a role's powers have lapsed. {@see roundTrip()} is
 * the one place that decides, for every screen, whether a refused call asks the dialog or is shown as
 * refused.
 *
 * The person presses the action's button. The API refuses before it does anything; the form is kept in
 * the session store under a random state, the proof is begun at the API (`beginFreshProof`, or
 * `beginSecondFactorAgain`), and the browser goes back to the page the form came from with the dialog
 * drawn over it ({@see ConfirmDialog}). A page that only reads is kept the same way and drawn refused with
 * the dialog over it. The answer is posted with the state to the kept form's own address, where
 * {@see ConfirmAndResume} gives it ({@see answer()}) and, once it is given, puts the kept fields back and
 * lets the screen send the form, so the action goes through on that one press; a page's answer goes to
 * `/confirm`, which gives it and opens the page again. Where the refusal is `secondFactorNeeded` and the
 * operation also asks a proof ({@see OperationProofs}), the proof is asked at once: one answer with a
 * second factor does both. A call still refused for the same reason after that is shown as refused, and
 * never asked again; one refused for the other reason is asked once for it. The form or page carries the
 * dialogs it went through ({@see PendingProof::tripsMade()}), on the request it is sent as and on the
 * page opened again.
 *
 * What the person typed never goes back to the browser: the dialog carries only the state, and the kept
 * fields are put back on the frontend's own server. The session entry holds what waits without its
 * fields, which are kept apart, encrypted, each for the form's own life ({@see KeptFields}), so a browser
 * that never comes back leaves nothing typed past the form's end. A kept form never holds a sign-in
 * secret ({@see SecretFields::neverKept()}): a form that takes one asks its proof on its own page, and a
 * refused call whose form holds one, or a page whose address holds a link's secret, is shown refused and
 * kept nowhere. The dialog's own answer is taken off the request before any screen reads it, and is
 * never kept. A second press of Confirm finds the state marked and is answered as already sent, with no
 * call, also when it waited behind the first on the session the proof replaced: the old session is left
 * holding that mark and nothing else, and its answer sets no cookie, so the browser stays on the new one.
 * A wrong answer draws the dialog again with the server's words and fresh options, under the proof the
 * server answers then; the form still waits. Nothing is begun or kept where the API cannot say who is
 * signed in. Who is signed in is asked before a kept form is taken: where the API cannot say, the form
 * waits on, after a new sign-in too. Where the server says the browser is not signed in to the session that asked (`signInNeeded`), as
 * it does to a browser signed in before its handle was kept, whether at the answer or when the proof is
 * begun or begun again, the frontend's sign-in is ended, the form or page is kept across a new sign-in for
 * the same person only, for the time the second factor is waited for, and asked again at `/confirm/again`.
 * A role holder with no second factor to give is led to set one up, and nothing is kept.
 *
 * The dialog of a form is drawn over the page the form was sent from, when the frontend opens that page
 * by its address; a form sent from a page that is itself the answer to a form, as the review of a role's
 * change is, is drawn over the page at the form's own address instead, and over the face's home when
 * there is none. The dialog is kept with what waits, not for one page draw: a reload, Back or another
 * page first draws it again over its page while the form waits there for the person signed in, and its
 * Cancel still drops the form.
 *
 * A few forms wait at most, the oldest forgotten first; beside them a few pages that ask their own proof
 * and wait for its emailed link, and one page under a dialog, a newer one replacing the older. A form
 * waits as long as its proof, or a while for the second factor, and one that has run out is dropped from
 * the store on every request through the browser's session ({@see prune()}).
 */
final readonly class FreshProofs
{
    /** The session key the waiting forms are kept under, by state. */
    public const string SESSION_KEY = 'freshProofs.pending';

    /** The session key of the states whose answer was sent, so a second press is told so. */
    public const string SENT_KEY = 'freshProofs.sent';

    /** The session key of a form kept while the person signs in again (`signInNeeded`). */
    public const string AFTER_SIGN_IN_KEY = 'freshProofs.afterSignIn';

    /** The flashed key that names the page opened again after a dialog, by its path, with the dialogs it went through. */
    public const string REOPENED_KEY = 'freshProofs.reopened';

    /** The flashed key that says a refusal came straight after a dialog, so it asks none again. */
    public const string REFUSED_AGAIN_KEY = 'freshProofs.refusedAgain';

    /** The session key of the dialog drawn over its page while what it asks for waits. */
    public const string DIALOG_KEY = 'freshProofs.dialog';

    /** The session key of the dialog that leads a role holder to set up a second factor, drawn once. */
    public const string SET_UP_KEY = 'freshProofs.setUp';

    /**
     * The session key that marks a session left behind when a proof replaced it, holding only the sent
     * mark for a second press that waited behind the first; its answer sets no cookie.
     */
    public const string LEFT_BEHIND_KEY = 'freshProofs.leftBehind';

    /** The key, in what is kept across a new sign-in, of where a form's fields are kept apart. */
    private const string FIELDS_AT = 'fieldsAt';

    /** The field every answer of the dialog sends its state in. */
    public const string STATE_FIELD = '_freshProof';

    /** The field that names the way the person answers by. */
    public const string WAY_FIELD = 'way';

    /** The field of the answer itself: a code, a recovery code, a password or a passkey's answer. */
    public const string ANSWER_FIELD = 'answer';

    /** The field of the password in use, where the proof asks it beside the way. */
    public const string PASSWORD_IN_USE_FIELD = 'passwordInUse';

    /** The id of the dialog's element, which a page's link to it names. */
    public const string DIALOG_ID = 'confirmDialog';

    /** The frontend's address a page's answer is sent to. */
    public const string PAGE_ANSWER_PATH = '/confirm';

    /** The request attribute that marks a form sent after its dialog was answered. */
    public const string RESUMED = 'freshProofs.resumed';

    /** The request attribute that holds the page a form sent after its dialog was first sent from. */
    public const string RESUMED_FROM = 'freshProofs.resumedFrom';

    /** The request attribute that holds the dialogs a form sent after one went through. */
    public const string RESUMED_TRIPS = 'freshProofs.resumedTrips';

    /** How long a form waits for the second factor, in seconds. */
    public const int SECOND_FACTOR_WAIT_SECONDS = 900;

    /** How many forms may wait at once, beside one page. */
    public const int MOST_WAITING = 5;

    /** How many random bytes make a state. */
    private const int STATE_BYTES = 24;

    /** What a press by link is told where the link that landed last gives another proof than the form's. */
    private const string OTHER_LINK = 'That link was for another action. Open the newest link we sent you, in this browser.';

    /**
     * @param  ApiClient  $api  The API, which begins and takes the proof.
     * @param  Store  $session  The browser's session, where the form waits.
     * @param  RandomSource  $random  Each state.
     * @param  UrlGenerator  $urls  The frontend's own pages.
     * @param  ClockInterface  $clock  Whether a waiting form has run out.
     * @param  CurrentPerson  $person  Who is signed in, whom a kept form belongs to.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     * @param  SignedInSession  $signedIn  Whether anyone is signed in here.
     * @param  AdminFeedback  $feedback  A refusal carried to the page the browser goes back to.
     * @param  Router  $router  Which addresses the frontend opens as a page.
     * @param  SignInFlow  $signIn  Ends the sign-in when the server no longer knows it.
     * @param  KeptFields  $fields  The fields of each kept form, apart from the session entry.
     * @param  ProofLinks  $links  The link that last landed in this browser, which a press by link must name.
     */
    public function __construct(
        private ApiClient $api,
        private Store $session,
        private RandomSource $random,
        private UrlGenerator $urls,
        private ClockInterface $clock,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
        private SignedInSession $signedIn,
        private AdminFeedback $feedback,
        private Router $router,
        private SignInFlow $signIn,
        private KeptFields $fields,
        private ProofLinks $links,
    ) {}

    /**
     * What a refused call leads to, for every screen: the dialog, or the refusal shown. A call refused
     * `freshProofNeeded`, for an operation that names its record, asks the proof; one refused
     * `secondFactorNeeded` asks the second factor again, or the proof at once where the operation also
     * asks one. A form goes back to the page it was sent from with the dialog over it; a page is drawn
     * refused with the dialog over it. A request that is itself the form sent, or the page opened again,
     * after a dialog of the same kind never asks it again: the refusal is shown, and it says so to the
     * page drawn next. After a dialog of the other kind it asks, carrying the dialog it went through.
     *
     * @param  ShownRefusal  $refusal  The API's refusal, as a page shows it.
     * @param  string  $operationId  The operation that refused.
     * @param  ?array<string, string>  $proofFor  Its path parameters by name, which name the record a fresh
     *                                            proof is for; null for an operation that never asks one.
     * @param  Request  $request  The form the person sent, or the page they asked for.
     * @return RedirectResponse|ShownRefusal Back to the form's page with the dialog, or to sign in again
     *                                       where the server no longer knows the browser's sign-in; or the
     *                                       refusal to show: the call's own, which a page is drawn with
     *                                       under the dialog, the API's refusal to begin a proof, or, where
     *                                       the API cannot say who is signed in, words that say so.
     */
    public function roundTrip(ShownRefusal $refusal, string $operationId, ?array $proofFor, Request $request): RedirectResponse|ShownRefusal
    {
        $code = $refusal->knownCode();
        if ($code !== RefusalCode::FreshProofNeeded && $code !== RefusalCode::SecondFactorNeeded) {
            return $refusal;
        }
        $kind = $code === RefusalCode::SecondFactorNeeded ? ProofKind::SecondFactor : ProofKind::FreshProof;
        $trips = self::tripsMadeFor($request);
        if (in_array($kind, $trips, true)) {
            $this->session->flash(self::REFUSED_AGAIN_KEY, true);

            return $refusal;
        }
        if (SecretFields::neverKept($request) || $this->dialogStandsFor($request)) {
            return $refusal;
        }
        $asksProof = $proofFor !== null && ($kind === ProofKind::FreshProof || self::asksAProof($operationId));
        if (! $asksProof && $kind === ProofKind::FreshProof) {
            return $refusal;
        }
        if ($this->person->id() === null) {
            return ShownRefusal::of(PortalRefusals::unreadable());
        }
        $draft = $this->draft($operationId, $asksProof ? $proofFor : [], $request);
        $waitFor = $asksProof ? ProofKind::FreshProof : ProofKind::SecondFactor;
        $madeBefore = $asksProof && $kind === ProofKind::SecondFactor ? [...$trips, ProofKind::SecondFactor] : $trips;
        $state = $this->wait($draft, $waitFor, $madeBefore, $kind === ProofKind::SecondFactor);
        if ($state instanceof ShownRefusal) {
            if ($state->knownCode() !== RefusalCode::SignInNeeded) {
                return $state;
            }
            $this->keepAcrossSignIn($draft->waitingFor($waitFor, null, null, $madeBefore));

            return $this->signInAgain();
        }

        return $request->isMethod('GET') ? $refusal : new RedirectResponse($this->drawnAt($draft), 303);
    }

    /**
     * The way on from a page shown with a refusal: for `secondFactorNeeded` on a page, the page is kept,
     * the dialog is drawn over it, and the link to the dialog is answered. Nothing for any other refusal,
     * for a form's refusal shown on the page it came back to, or straight after a dialog for the second
     * factor.
     *
     * @param  ShownRefusal  $refusal  The refusal the page shows.
     * @param  Request  $request  The page's request.
     * @return ?string The address to follow to the dialog; null when there is no way on but signing in again.
     */
    public function wayOn(ShownRefusal $refusal, Request $request): ?string
    {
        if ($refusal->knownCode() !== RefusalCode::SecondFactorNeeded || ! $request->isMethod('GET')
            || in_array(ProofKind::SecondFactor, self::tripsMadeFor($request), true) || $this->session->get(self::REFUSED_AGAIN_KEY) === true) {
            return null;
        }
        if ($this->dialogStandsFor($request)) {
            return '#'.self::DIALOG_ID;
        }
        if ($this->person->id() === null) {
            return null;
        }
        $state = $this->wait($this->draft('readPage', [], $request), ProofKind::SecondFactor, []);

        return $state instanceof ShownRefusal ? null : '#'.self::DIALOG_ID;
    }

    /**
     * The dialog the page being drawn now shows: the one kept for that page while what it asks for still
     * waits there for the person signed in, so a reload or Back draws it again; or the one that leads a
     * role holder to set up a second factor, which is drawn once and keeps nothing.
     *
     * @param  string  $path  The page's path.
     */
    public function dialogFor(string $path): ?ConfirmDialog
    {
        $setUp = $this->session->get(self::SET_UP_KEY);
        $setUp = is_array($setUp) ? ConfirmDialog::fromStored($setUp) : null;
        if ($setUp !== null && $setUp->shownAt === $path) {
            return $setUp;
        }
        $stored = $this->session->get(self::DIALOG_KEY);
        $dialog = is_array($stored) ? ConfirmDialog::fromStored($stored) : null;
        if ($dialog === null || $dialog->shownAt !== $path) {
            return null;
        }

        return $this->waitingUnder($dialog->state) !== null ? $dialog : null;
    }

    /**
     * Give the dialog's answer, sent with a state: the one step every answer passes, at a kept form's own
     * address and at `/confirm`. Who is signed in is asked first; the state is marked sent before the
     * API is called, so a second press is told so with no call; the way and the answer are taken off the
     * request once the API has answered, and stay on it through a failure, so the failure is drawn as
     * the plain error page of a request that carries a secret (App\Support\SecretFields). Once given, a
     * kept form's fields are put back into the request, which the screen then sends; a page is opened
     * again.
     *
     * @param  string  $state  The state the answer carries.
     * @param  Request  $request  The answer.
     * @return PendingProof|RedirectResponse|ConfirmOutcome The form, given and put back into the request for
     *                                                      its screen to send; the page opened again, or
     *                                                      the dialog again after a wrong answer; or why
     *                                                      nothing was given ({@see ConfirmAnswers}).
     */
    public function answer(string $state, Request $request): PendingProof|RedirectResponse|ConfirmOutcome
    {
        $way = self::field($request, self::WAY_FIELD);
        $given = self::field($request, self::ANSWER_FIELD);
        $passwordInUse = $request->request->has(self::PASSWORD_IN_USE_FIELD) ? self::field($request, self::PASSWORD_IN_USE_FIELD) : null;
        if ($this->wasSent($state)) {
            return ConfirmOutcome::AlreadySent;
        }
        if (! $this->signedIn->isSignedIn()) {
            return ConfirmOutcome::NothingWaits;
        }
        if ($this->person->id() === null) {
            return ConfirmOutcome::Unreachable;
        }
        $pending = $this->waitingUnder($state);
        if ($pending === null || ! self::answers($pending, $request)) {
            return ConfirmOutcome::NothingWaits;
        }
        $this->markSent($state);
        try {
            $outcome = $this->give($pending, $way, $given, $passwordInUse);
        } catch (\Throwable $failure) {
            $this->unmarkSent($state);

            throw $failure;
        }
        foreach ([self::WAY_FIELD, self::ANSWER_FIELD, self::PASSWORD_IN_USE_FIELD, self::STATE_FIELD] as $field) {
            $request->request->remove($field);
        }
        if ($outcome instanceof ShownRefusal) {
            $this->unmarkSent($state);
            if ($outcome->knownCode() !== RefusalCode::SignInNeeded) {
                return $this->askAgain($state, $pending, $outcome);
            }
            $this->take($state);
            $this->keepAcrossSignIn($pending);

            return ConfirmOutcome::SignInAgain;
        }

        return $this->given($state, $pending, $request);
    }

    /**
     * Keep a page that asks its own proof, for a proof whose emailed link was asked from it, so the page
     * the link opens has something to confirm: the press there gives the proof at `/confirm` and opens
     * the page again, where the person sends the change, which the proof given lets through. Only the
     * page's address and the proof's id are kept, never a field of its form, so nothing typed waits; it
     * waits as long as the proof, kept apart from the page under a dialog, so neither replaces the other.
     *
     * @param  BegunFreshProof  $begun  The proof the page began, as `beginFreshProof` answered it.
     * @param  string  $operationId  The operation the proof is for.
     * @param  array<string, string>  $pathParameters  Its path parameters, by name.
     * @param  string  $pagePath  The page's path on the frontend.
     * @return string The state it waits under.
     */
    public function pageWaitsForLink(BegunFreshProof $begun, string $operationId, array $pathParameters, string $pagePath): string
    {
        $state = $this->newState();
        $this->keep($state, new PendingProof(
            $operationId,
            'GET',
            $pagePath,
            [],
            $begun->id,
            $begun->expiresAt->getTimestamp(),
            null,
            $pathParameters,
            $this->person->id(),
            forLink: true,
        ));

        return $state;
    }

    /**
     * What waits for a proof, for the person signed in now, with the state it waits under: what a proof's
     * link, opened in this browser, gives the proof for, which the frontend derives from the kept form and
     * never from what the browser sends.
     *
     * @param  string  $freshProofId  The proof's id, as `beginFreshProof` answered it and the opened link names it.
     * @return ?array{0: string, 1: PendingProof} Null when nothing of theirs waits for it.
     */
    public function waitingForProof(string $freshProofId): ?array
    {
        foreach (array_reverse(array_keys($this->waiting())) as $state) {
            $pending = $this->waitingUnder($state);
            if ($pending !== null && $pending->kind === ProofKind::FreshProof && $pending->proofId === $freshProofId) {
                return [$state, $pending];
            }
        }

        return null;
    }

    /**
     * The form that waits under a state for the person signed in now, with its fields, left waiting.
     *
     * @param  string  $state  The state.
     * @return ?PendingProof Null when nothing waits under it for them, or its fields have run out.
     */
    public function waitingUnder(string $state): ?PendingProof
    {
        $stored = $this->waiting()[$state] ?? null;
        $pending = is_array($stored) ? PendingProof::fromStored($stored) : null;

        return $pending !== null && $pending->belongsTo($this->person->id()) ? $this->withFields($pending, $state) : null;
    }

    /**
     * Drop the form that waits under a state, as Cancel does.
     *
     * @param  string  $state  The state.
     * @return ?string The page the dialog was drawn on, to go back to; null when nothing of the person's waited under it.
     */
    public function cancel(string $state): ?string
    {
        $pending = $this->waitingUnder($state);
        if ($pending === null) {
            return null;
        }
        $this->take($state);

        return $this->drawnAt($pending);
    }

    /**
     * Whether the answer under a state was already sent: a second press of Confirm.
     *
     * @param  string  $state  The state the answer carried.
     */
    public function wasSent(string $state): bool
    {
        return array_key_exists($state, $this->stored(self::SENT_KEY));
    }

    /**
     * End the frontend's sign-in, keeping the form kept across a new sign-in, which signing out would
     * forget with the rest of the browser's session, and send the browser to sign in, coming back by
     * `/confirm/again`.
     */
    public function signInAgain(): RedirectResponse
    {
        $kept = $this->session->get(self::AFTER_SIGN_IN_KEY);
        $this->signIn->signOut();
        if (is_array($kept)) {
            $this->session->put(self::AFTER_SIGN_IN_KEY, $kept);
        }

        return new RedirectResponse($this->urls->route('signIn.start', ['returnTo' => $this->urls->route('confirm.again', [], false)], false), 303);
    }

    /**
     * The face the form kept across a new sign-in belongs to, by its path, whose layout its pages are drawn in.
     *
     * @return Face The public face when nothing is kept.
     */
    public function faceKeptAcrossSignIn(): Face
    {
        $stored = $this->session->get(self::AFTER_SIGN_IN_KEY);
        $pending = is_array($stored) ? PendingProof::fromStored($stored) : null;

        return Face::of($pending?->path);
    }

    /**
     * Carry on with the form kept while the person signed in again: a page is opened again; a form asks
     * anew what it waited for, under a new state, and goes back to its page with the dialog. It is read
     * and left kept until that is done: where the API cannot say who is signed in, or will not begin what
     * the form waits for, it still waits, and the person may come back to `/confirm/again`. It is
     * forgotten only when it is another person's, has run out, or has been opened or asked anew.
     *
     * @return RedirectResponse|ShownRefusal|ConfirmOutcome|null Where the browser goes on to; the API's
     *                                                           refusal to begin; that the API cannot say
     *                                                           who is signed in now
     *                                                           ({@see ConfirmOutcome::Unreachable}); null
     *                                                           when nothing waits for the person signed in now.
     */
    public function afterSignIn(): RedirectResponse|ShownRefusal|ConfirmOutcome|null
    {
        $stored = $this->session->get(self::AFTER_SIGN_IN_KEY);
        $pending = is_array($stored) ? PendingProof::fromStored($stored) : null;
        if (! is_array($stored) || $pending === null || $pending->hasRunOut($this->clock->now()->getTimestamp())) {
            $this->forgetAcrossSignIn();

            return null;
        }
        if ($this->person->id() === null) {
            return ConfirmOutcome::Unreachable;
        }
        $fields = $pending->isPage() ? $pending->input : $this->fieldsAcrossSignIn($stored);
        if (! $pending->belongsTo($this->person->id()) || $fields === null) {
            $this->forgetAcrossSignIn();

            return null;
        }
        if ($pending->isPage()) {
            $this->forgetAcrossSignIn();

            return new RedirectResponse($pending->pageAddress(), 303);
        }
        $pending = $pending->holding($fields);
        $state = $this->wait($pending, $pending->kind, $pending->madeBefore);
        if ($state instanceof ShownRefusal) {
            return $state;
        }
        $this->forgetAcrossSignIn();

        return new RedirectResponse($this->drawnAt($pending), 303);
    }

    /**
     * The page a form sent after its dialog was first sent from, which a refusal goes back to.
     *
     * @param  Request  $request  The request.
     * @return ?string Its path and query; null for a request that is not a form sent after a dialog, or
     *                 whose page the browser did not say.
     */
    public static function resumedFrom(Request $request): ?string
    {
        $from = $request->attributes->get(self::RESUMED_FROM);

        return is_string($from) ? $from : null;
    }

    /**
     * Whether a request is a form sent, or a page opened again, after a dialog, so a screen does not ask
     * another of the same kind.
     *
     * @param  Request  $request  The request.
     */
    public static function wasResumed(Request $request): bool
    {
        return self::tripsMadeFor($request) !== [];
    }

    /**
     * The dialogs a request went through, when it is a form sent or a page opened again after one.
     *
     * @param  Request  $request  The request.
     * @return list<ProofKind> Empty for a request that is neither.
     */
    public static function tripsMadeFor(Request $request): array
    {
        if ($request->attributes->get(self::RESUMED) === true) {
            $trips = $request->attributes->get(self::RESUMED_TRIPS);

            return is_array($trips) ? array_values(array_filter($trips, static fn (mixed $trip): bool => $trip instanceof ProofKind)) : [ProofKind::FreshProof];
        }
        if (! $request->isMethod('GET') || ! $request->hasSession()) {
            return [];
        }
        $reopened = $request->session()->get(self::REOPENED_KEY);
        if (! is_array($reopened) || ($reopened['path'] ?? null) !== $request->getPathInfo()) {
            return [];
        }
        $trips = [];
        foreach (is_array($reopened['trips'] ?? null) ? $reopened['trips'] : [] as $trip) {
            $kind = is_string($trip) ? ProofKind::tryFrom($trip) : null;
            if ($kind !== null) {
                $trips[] = $kind;
            }
        }

        return $trips;
    }

    /**
     * Drop from the session store whatever has run out: a waiting form or page, a sent state past the
     * time it is remembered, and the form kept across a new sign-in; and remove the fields of every
     * browser's kept form whose end has come ({@see KeptFields::sweep()}). Run on every request through
     * a browser's session ({@see ConfirmAndResume}), so a kept form's fields are gone at its end whether
     * or not the person comes back for it.
     */
    public function prune(): void
    {
        $this->fields->sweep();
        foreach ([self::SESSION_KEY, self::SENT_KEY] as $key) {
            $this->stored($key);
        }
        $across = $this->session->get(self::AFTER_SIGN_IN_KEY);
        if ($across === null) {
            return;
        }
        $pending = is_array($across) ? PendingProof::fromStored($across) : null;
        if ($pending === null || $pending->hasRunOut($this->clock->now()->getTimestamp())) {
            $this->forgetAcrossSignIn();
        }
    }

    /**
     * Give the browser's session a new id, destroying the entry under the old one, and write it at once:
     * what every fresh proof given on the frontend does (SEC-19), in the dialog and on a page that asks its
     * own proof alike, so a copy of the cookie taken before the proof names nothing.
     *
     * @param  Store  $session  The browser's session.
     * @return string The id it had, which names nothing now.
     */
    public static function newSessionId(Store $session): string
    {
        $old = $session->getId();
        $session->regenerate(true);
        SessionSignInStore::writeNow($session);

        return $old;
    }

    /**
     * Whether a page being drawn already has the dialog it would ask: one kept for its path, for a form
     * sent from it, or for this very page with the same query. A page of the same path with another query
     * asks anew, so the dialog's answer opens the page asked for last.
     *
     * @param  Request  $request  The request.
     */
    private function dialogStandsFor(Request $request): bool
    {
        if (! $request->isMethod('GET')) {
            return false;
        }
        $dialog = $this->dialogFor($request->getPathInfo());
        if ($dialog === null || $dialog->setUpDue) {
            return $dialog !== null;
        }
        $pending = $this->waitingUnder($dialog->state);

        return $pending !== null && (! $pending->isPage() || $pending->pageAddress() === $this->draft('readPage', [], $request)->pageAddress());
    }

    /**
     * Begin what a form or page waits for at the API, keep it under a new state, and keep the dialog
     * for the page it is drawn on, for as long as it waits. For a role holder who has no second factor to
     * give, the dialog that leads them to set one up is drawn once instead, and nothing is kept: for a
     * form refused for the second factor whose operation also asks a proof, that is asked of the API
     * where the proof begun offers no second factor (R273).
     *
     * @param  PendingProof  $draft  The form or page.
     * @param  ProofKind  $kind  What it waits for.
     * @param  list<ProofKind>  $madeBefore  The dialogs it already went through.
     * @param  bool  $forSecondFactor  Whether the call was refused for the second factor.
     * @return string|ShownRefusal|null The state it waits under; the API's refusal to begin; null where
     *                                  the set-up dialog was drawn and nothing waits.
     */
    private function wait(PendingProof $draft, ProofKind $kind, array $madeBefore, bool $forSecondFactor = false): string|ShownRefusal|null
    {
        $waiting = $draft->waitingFor($kind, null, null, $madeBefore);
        $begun = $this->begin($waiting);
        if ($begun instanceof ShownRefusal) {
            return $begun;
        }
        if ($forSecondFactor && $begun instanceof BegunFreshProof && ! self::offersASecondFactor($begun)) {
            $again = $this->begin($draft->waitingFor(ProofKind::SecondFactor, null, null, $madeBefore));
            if ($again instanceof SecondFactorAgain && $again->state === SecondFactorAgainState::SetUpDue) {
                $begun = $again;
            }
        }
        if ($begun instanceof SecondFactorAgain && $begun->state === SecondFactorAgainState::SetUpDue) {
            $this->showSetUp($waiting, $begun);

            return null;
        }
        $pending = $begun instanceof BegunFreshProof
            ? $waiting->waitingFor($kind, $begun->id, $begun->expiresAt->getTimestamp(), $madeBefore)
            : $waiting->waitingFor($kind, null, $this->clock->now()->getTimestamp() + self::SECOND_FACTOR_WAIT_SECONDS, $madeBefore);
        $state = $this->newState();
        $this->keep($state, $pending);
        $this->showDialog($state, $pending, $begun, null);

        return $state;
    }

    /**
     * Begin a proof or the second factor again at the API, for a form or page.
     *
     * @param  PendingProof  $pending  What waits, and for what.
     * @return BegunFreshProof|SecondFactorAgain|ShownRefusal What the API answered, or its refusal as a page shows it.
     */
    private function begin(PendingProof $pending): BegunFreshProof|SecondFactorAgain|ShownRefusal
    {
        if ($pending->kind === ProofKind::SecondFactor) {
            $again = $this->api->beginSecondFactorAgain();

            return $again instanceof Refusal ? $this->refusals->forPerson($again, 'beginSecondFactorAgain') : $again;
        }
        $begun = $this->api->beginFreshProof(new BeginFreshProofRequest($pending->operationId, $pending->pathParameters));

        return $begun instanceof Refusal ? $this->refusals->forPerson($begun, 'beginFreshProof') : $begun;
    }

    /**
     * Keep the dialog for the page it is drawn on, for as long as what it asks for waits.
     *
     * @param  string  $state  The state the form or page waits under.
     * @param  PendingProof  $pending  The form or page.
     * @param  BegunFreshProof|SecondFactorAgain  $begun  What the API answered.
     * @param  ?ShownRefusal  $error  The answer refused just now.
     */
    private function showDialog(string $state, PendingProof $pending, BegunFreshProof|SecondFactorAgain $begun, ?ShownRefusal $error): void
    {
        $this->session->put(self::DIALOG_KEY, ConfirmDialog::begun($state, $pending, self::pathOf($this->drawnAt($pending)), $this->sendTo($pending), $begun, $error)->toArray());
    }

    /**
     * Draw, once, the dialog that leads a role holder with no second factor to set one up, keeping
     * nothing: for the next request after a form, for this one for a page.
     *
     * @param  PendingProof  $draft  The form or page.
     * @param  SecondFactorAgain  $setUpDue  What the API answered.
     */
    private function showSetUp(PendingProof $draft, SecondFactorAgain $setUpDue): void
    {
        $dialog = ConfirmDialog::begun('', $draft->waitingFor(ProofKind::SecondFactor, null, null, $draft->madeBefore), self::pathOf($this->drawnAt($draft)), $this->sendTo($draft), $setUpDue)->toArray();
        if ($draft->isPage()) {
            $this->session->now(self::SET_UP_KEY, $dialog);
        } else {
            $this->session->flash(self::SET_UP_KEY, $dialog);
        }
    }

    /**
     * Whether a proof begun offers a way that is a second factor, which also brings a role's powers back.
     *
     * @param  BegunFreshProof  $begun  The proof.
     */
    private static function offersASecondFactor(BegunFreshProof $begun): bool
    {
        foreach ($begun->ways as $way) {
            $known = $way instanceof ProofWay ? $way : ProofWay::tryFrom($way);
            if ($known !== null && $known !== ProofWay::Password && $known !== ProofWay::EmailedLink) {
                return true;
            }
        }

        return false;
    }

    /**
     * Give the answer at the API.
     *
     * @param  PendingProof  $pending  What waits, with the proof's id.
     * @param  string  $way  The way the person answered by, as the dialog named it.
     * @param  string  $answer  What they typed, or the passkey's answer.
     * @param  ?string  $passwordInUse  The password in use, where the dialog asked it.
     * @return true|ShownRefusal Given, or the refusal in the server's words.
     */
    private function give(PendingProof $pending, string $way, #[\SensitiveParameter] string $answer, #[\SensitiveParameter] ?string $passwordInUse): true|ShownRefusal
    {
        if ($pending->kind === ProofKind::FreshProof && $way === ProofWay::EmailedLink->value) {
            $landing = $this->links->landing();
            if ($landing === null || $landing->outcome !== LandingOutcome::Opened || $landing->freshProofId !== $pending->proofId || $landing->personId !== $pending->personId) {
                return new ShownRefusal(RefusalCode::LinkNotWorking->value, self::OTHER_LINK);
            }
            $byLink = $this->api->giveFreshProofByLink();
            if ($byLink instanceof Refusal) {
                return $this->refusals->forPerson($byLink, 'giveFreshProofByLink');
            }

            return $byLink->freshProofId === $pending->proofId ? true : new ShownRefusal(RefusalCode::LinkNotWorking->value, self::OTHER_LINK);
        }
        $known = GiveFreshProofRequestWay::tryFrom($way);
        if ($known === null) {
            return new ShownRefusal(RefusalCode::Malformed->value, 'Answer by one of the ways shown.');
        }
        if ($pending->kind === ProofKind::SecondFactor) {
            $again = $this->api->giveSecondFactorAgain(new GiveSecondFactorAgainRequest($known, $answer));

            return $again instanceof Refusal ? $this->refusals->forPerson($again, 'giveSecondFactorAgain') : true;
        }
        $given = $this->api->giveFreshProof((string) $pending->proofId, new GiveFreshProofRequest($known, $answer, $passwordInUse ?? Omitted::Field));

        return $given instanceof Refusal ? $this->refusals->forPerson($given, 'giveFreshProof') : true;
    }

    /**
     * Carry on once the answer is given: the form waits no more, the browser's session id is replaced, as
     * at each proof (SEC-19), and the store is written at once, so a request that dies after the sending
     * does not leave the form to be sent a second time. Under the old id a session is left that holds the
     * sent mark and the old forgery secret alone, so a second press that waited behind this one on the old
     * session's lock is told it was sent ({@see leaveBehind()}). A page is opened again; a form's fields
     * are put back into the request, in place of everything the answer carried.
     *
     * @param  string  $state  The state.
     * @param  PendingProof  $pending  The form or page.
     * @param  Request  $request  The answer, which becomes the form's sending.
     */
    private function given(string $state, PendingProof $pending, Request $request): PendingProof|RedirectResponse
    {
        $this->take($state);
        if ($pending->isPage()) {
            $this->session->flash(self::REOPENED_KEY, [
                'path' => $pending->path,
                'trips' => array_map(static fn (ProofKind $trip): string => $trip->value, $pending->tripsMade()),
            ]);
        }
        $forgerySecret = $this->session->token();
        $this->leaveBehind(self::newSessionId($this->session), $forgerySecret, $state);
        if ($pending->isPage()) {
            return new RedirectResponse($pending->pageAddress(), 303);
        }
        $request->request->replace($pending->input);
        $request->attributes->set(self::RESUMED, true);
        $request->attributes->set(self::RESUMED_FROM, $pending->from);
        $request->attributes->set(self::RESUMED_TRIPS, $pending->tripsMade());

        return $pending;
    }

    /**
     * Draw the dialog again after a wrong answer, with the server's words and the proof begun again for
     * fresh options. Where the server answers another proof, as when the first was given from another tab
     * or ran out by its clock, the form waits on under the same state for that one, so the next answer
     * gives it. Where the browser is no longer signed in at the server, the form is kept across a new
     * sign-in. Where the proof cannot be begun again for another reason, the form waits no more, and the
     * page says why.
     *
     * @param  string  $state  The state.
     * @param  PendingProof  $pending  The form or page.
     * @param  ShownRefusal  $refused  The refusal of the answer.
     */
    private function askAgain(string $state, PendingProof $pending, ShownRefusal $refused): RedirectResponse
    {
        $begun = $this->begin($pending);
        if ($begun instanceof ShownRefusal) {
            $this->take($state);
            if ($begun->knownCode() === RefusalCode::SignInNeeded) {
                $this->keepAcrossSignIn($pending);

                return $this->signInAgain();
            }
            $this->feedback->refused($begun);

            return new RedirectResponse($this->drawnAt($pending), 303);
        }
        if ($begun instanceof BegunFreshProof && ($begun->id !== $pending->proofId || $begun->expiresAt->getTimestamp() !== $pending->expiresAt)) {
            $pending = $pending->waitingFor($pending->kind, $begun->id, $begun->expiresAt->getTimestamp(), $pending->madeBefore);
            $this->keep($state, $pending);
        }
        $this->showDialog($state, $pending, $begun, $refused);

        return new RedirectResponse($this->drawnAt($pending), 303);
    }

    /**
     * Keep a form or page across a new sign-in, for the same person, waiting for what it asked with
     * nothing begun, for the time the second factor is waited for: the proof it waited for, if any, is
     * dead with the sign-in it was asked on. The one way both an answer refused and a proof that could not
     * be begun keep it. A form's fields are kept apart, as while it waits under a state.
     *
     * @param  PendingProof  $pending  The form or page, with its fields.
     */
    private function keepAcrossSignIn(PendingProof $pending): void
    {
        $this->forgetAcrossSignIn();
        $kept = $pending->waitingFor($pending->kind, null, $this->clock->now()->getTimestamp() + self::SECOND_FACTOR_WAIT_SECONDS, $pending->madeBefore);
        if ($kept->isPage()) {
            $this->session->put(self::AFTER_SIGN_IN_KEY, $kept->toArray());

            return;
        }
        $fieldsAt = $this->newState();
        $this->fields->keep($fieldsAt, $kept->input, (int) $kept->expiresAt);
        $this->session->put(self::AFTER_SIGN_IN_KEY, [...$kept->holding([])->toArray(), self::FIELDS_AT => $fieldsAt]);
    }

    /**
     * The fields of the form kept across a new sign-in.
     *
     * @param  array<array-key, mixed>  $stored  What the session holds of it.
     * @return ?array<array-key, mixed> Null where they are kept nowhere any more.
     */
    private function fieldsAcrossSignIn(array $stored): ?array
    {
        $fieldsAt = $stored[self::FIELDS_AT] ?? null;

        return is_string($fieldsAt) ? $this->fields->read($fieldsAt) : null;
    }

    /**
     * Forget the form kept across a new sign-in, with its fields.
     */
    private function forgetAcrossSignIn(): void
    {
        $stored = $this->session->pull(self::AFTER_SIGN_IN_KEY);
        $fieldsAt = is_array($stored) ? ($stored[self::FIELDS_AT] ?? null) : null;
        if (is_string($fieldsAt)) {
            $this->fields->forget($fieldsAt);
        }
    }

    /**
     * A form or page as the session entry holds it, with a form's fields put back from where they are
     * kept apart.
     *
     * @param  PendingProof  $pending  What the session entry holds.
     * @param  string  $state  The state it waits under.
     * @return ?PendingProof Null for a form whose fields are kept nowhere any more.
     */
    private function withFields(PendingProof $pending, string $state): ?PendingProof
    {
        if ($pending->isPage()) {
            return $pending;
        }
        $fields = $this->fields->read($state);

        return $fields === null ? null : $pending->holding($fields);
    }

    /**
     * Leave under the id a proof replaced a session that holds nothing but the mark that a state's answer
     * was sent, with the forgery secret the pages of that session carried: a second press that waited on
     * the old session's lock then reads that it was sent, and its answer sets no cookie, so the browser
     * stays on the new session. It holds no sign-in, so a copy of the old cookie opens nothing.
     *
     * @param  string  $oldId  The id the proof replaced.
     * @param  string  $forgerySecret  The forgery secret of the old session's pages.
     * @param  string  $state  The state whose answer was sent.
     */
    private function leaveBehind(string $oldId, #[\SensitiveParameter] string $forgerySecret, string $state): void
    {
        $behind = clone $this->session;
        $behind->setId($oldId);
        $behind->flush();
        $behind->put('_token', $forgerySecret);
        $behind->put(self::SENT_KEY, [$state => $this->clock->now()->getTimestamp() + self::SECOND_FACTOR_WAIT_SECONDS]);
        $behind->put(self::LEFT_BEHIND_KEY, true);
        $behind->save();
    }

    /**
     * Take the form that waits under a state, so it is sent once: its entry, its fields and its dialog go.
     *
     * @param  string  $state  The state.
     * @return ?PendingProof Null when nothing waits under it; either way it waits no more.
     */
    private function take(string $state): ?PendingProof
    {
        $waiting = $this->waiting();
        if (! array_key_exists($state, $waiting)) {
            return null;
        }
        $pending = is_array($waiting[$state]) ? PendingProof::fromStored($waiting[$state]) : null;
        $pending = $pending === null ? null : $this->withFields($pending, $state);
        unset($waiting[$state]);
        $this->session->put(self::SESSION_KEY, $waiting);
        $this->fields->forget($state);
        if ($this->session->get(self::DIALOG_KEY.'.state') === $state) {
            $this->session->forget(self::DIALOG_KEY);
        }

        return $pending;
    }

    /**
     * Mark a state's answer sent, in the store at once, so a second press waiting behind this one is told so.
     *
     * @param  string  $state  The state.
     */
    private function markSent(string $state): void
    {
        $sent = $this->stored(self::SENT_KEY);
        $sent[$state] = $this->clock->now()->getTimestamp() + self::SECOND_FACTOR_WAIT_SECONDS;
        $this->session->put(self::SENT_KEY, array_slice($sent, -self::MOST_WAITING, null, true));
        SessionSignInStore::writeNow($this->session);
    }

    /**
     * Take the mark off a state whose answer was refused, so the person can answer again.
     *
     * @param  string  $state  The state.
     */
    private function unmarkSent(string $state): void
    {
        $sent = $this->stored(self::SENT_KEY);
        unset($sent[$state]);
        $this->session->put(self::SENT_KEY, $sent);
    }

    /**
     * A form or page as it would wait, before anything is begun for it.
     *
     * @param  string  $operationId  The operation that was refused.
     * @param  array<string, string>  $pathParameters  Its path parameters, which name the record.
     * @param  Request  $request  The form or the page.
     */
    private function draft(string $operationId, array $pathParameters, Request $request): PendingProof
    {
        $page = $request->isMethod('GET');

        return new PendingProof(
            $operationId,
            $request->method(),
            $request->getPathInfo(),
            self::inputOf($request),
            null,
            null,
            $page ? null : (self::resumedFrom($request) ?? $this->formPage($request)),
            $pathParameters,
            $this->person->id(),
        );
    }

    /**
     * Keep a form or a page under a state, a form's fields apart from the session entry until its end:
     * the oldest form forgotten past the most that may wait, the oldest page that waits for a link past
     * the most of those, and a page under a dialog replacing the one before it. None of the three
     * replaces another kind.
     *
     * @param  string  $state  The state.
     * @param  PendingProof  $pending  The form or the page, with its fields.
     */
    private function keep(string $state, PendingProof $pending): void
    {
        $waiting = $this->waiting();
        unset($waiting[$state]);
        if ($pending->isPage()) {
            $waiting[$state] = $pending->toArray();
        } else {
            $this->fields->keep($state, $pending->input, $pending->expiresAt ?? $this->clock->now()->getTimestamp() + self::SECOND_FACTOR_WAIT_SECONDS);
            $waiting[$state] = $pending->holding([])->toArray();
        }
        $groups = ['form' => [], 'link' => [], 'page' => []];
        foreach ($waiting as $waitingState => $entry) {
            $group = ! is_array($entry) || ($entry['method'] ?? null) !== 'GET' ? 'form' : (($entry['forLink'] ?? false) === true ? 'link' : 'page');
            $groups[$group][$waitingState] = $entry;
        }
        $kept = array_slice($groups['form'], -self::MOST_WAITING, null, true)
            + array_slice($groups['link'], -self::MOST_WAITING, null, true)
            + array_slice($groups['page'], -1, null, true);
        foreach (array_diff_key($waiting, $kept) as $forgotten => $entry) {
            $this->fields->forget((string) $forgotten);
        }
        $this->session->put(self::SESSION_KEY, $kept);
    }

    /**
     * Where the dialog of a form or page is drawn: over the page the form was sent from, or the page
     * itself; the home of the form's face when the browser did not say where it was.
     *
     * @param  PendingProof  $pending  The form or page.
     */
    private function drawnAt(PendingProof $pending): string
    {
        if ($pending->isPage()) {
            return $pending->pageAddress();
        }

        return $pending->from ?? $this->urls->route(Face::of($pending->path)->homeRoute(), [], false);
    }

    /**
     * Where the dialog's answer is sent: the kept form's own address, or `/confirm` for a page.
     *
     * @param  PendingProof  $pending  The form or page.
     */
    private function sendTo(PendingProof $pending): string
    {
        return $pending->isPage() ? self::PAGE_ANSWER_PATH : $pending->path;
    }

    /**
     * Whether a request is the answer to what waits: the same method to the kept form's own address, or
     * a post to `/confirm` for a page.
     *
     * @param  PendingProof  $pending  What waits.
     * @param  Request  $request  The answer.
     */
    private static function answers(PendingProof $pending, Request $request): bool
    {
        return $pending->isPage()
            ? $request->isMethod('POST') && $request->getPathInfo() === self::PAGE_ANSWER_PATH
            : $pending->method === $request->method() && $pending->path === $request->getPathInfo();
    }

    /**
     * Whether an operation also asks a fresh proof, as the contract declares it. An id the contract does
     * not have, as a page's reading is named, asks none.
     *
     * @param  string  $operationId  The operation.
     */
    private static function asksAProof(string $operationId): bool
    {
        try {
            return OperationProofs::of($operationId) !== FreshProof::None;
        } catch (\OutOfBoundsException) {
            return false;
        }
    }

    /**
     * A field of the answer as text; empty when it is missing or not text.
     *
     * @param  Request  $request  The answer.
     * @param  string  $name  The field.
     */
    private static function field(Request $request, string $name): string
    {
        $value = $request->request->get($name);

        return is_string($value) ? $value : '';
    }

    /**
     * A new random state.
     */
    private function newState(): string
    {
        return rtrim(strtr(base64_encode($this->random->bytes(self::STATE_BYTES)), '+/', '-_'), '=');
    }

    /**
     * What a request carries that is kept: a form's fields, or a page's query, without the forgery secret
     * and the method.
     *
     * @param  Request  $request  The request.
     * @return array<array-key, mixed>
     */
    private static function inputOf(Request $request): array
    {
        $input = $request->isMethod('GET') ? $request->query->all() : $request->request->all();
        unset($input['_token'], $input['_method']);

        return $input;
    }

    /**
     * The path of an address on the frontend, without its query.
     *
     * @param  string  $address  The address.
     */
    private static function pathOf(string $address): string
    {
        $path = parse_url($address, PHP_URL_PATH);

        return is_string($path) && $path !== '' ? $path : '/';
    }

    /**
     * The page the form being sent now was sent from, as its path and query on the frontend, where the
     * dialog is drawn: the path alone where the two together are not a path on the frontend, as for a
     * query that holds a backslash; when the frontend does not open that address as a page, as for a page
     * that is itself the answer to a form, the page at the form's own address.
     *
     * @param  Request  $request  The form.
     * @return ?string Null when neither is a page of the frontend.
     */
    private function formPage(Request $request): ?string
    {
        $previous = $this->urls->previous();
        $path = parse_url($previous, PHP_URL_PATH);
        if (is_string($path) && LocalPath::is($path) && $this->opensAsPage($path)) {
            $query = parse_url($previous, PHP_URL_QUERY);
            $whole = is_string($query) && $query !== '' ? $path.'?'.$query : $path;

            return LocalPath::is($whole) ? $whole : $path;
        }
        $own = $request->getPathInfo();

        return LocalPath::is($own) && $this->opensAsPage($own) ? $own : null;
    }

    /**
     * Whether the frontend opens a path as a page: a route of its own answers it for GET, the fallback
     * that answers every address no page has aside.
     *
     * @param  string  $path  The path.
     */
    private function opensAsPage(string $path): bool
    {
        try {
            return ! $this->router->getRoutes()->match(Request::create($path, 'GET'))->isFallback;
        } catch (NotFoundHttpException|MethodNotAllowedHttpException) {
            return false;
        }
    }

    /**
     * The forms that wait, by state, with any that has run out dropped from the store.
     *
     * @return array<string, mixed>
     */
    private function waiting(): array
    {
        return $this->stored(self::SESSION_KEY);
    }

    /**
     * What is kept under a session key, by state, with each entry that has run out dropped from the
     * store: a form whose end has passed, or a sent state past the time it is remembered.
     *
     * @param  string  $key  The session key.
     * @return array<string, mixed>
     */
    private function stored(string $key): array
    {
        $stored = $this->session->get($key);
        if (! is_array($stored)) {
            return [];
        }
        $now = $this->clock->now()->getTimestamp();
        $kept = [];
        foreach ($stored as $state => $entry) {
            $runOut = is_int($entry) ? $entry <= $now : (! is_array($entry) || (PendingProof::fromStored($entry)?->hasRunOut($now) ?? true));
            if (! $runOut) {
                $kept[(string) $state] = $entry;
            }
        }
        if (count($kept) !== count($stored)) {
            $this->session->put($key, $kept);
            if ($key === self::SESSION_KEY) {
                foreach (array_diff_key($stored, $kept) as $runOut => $entry) {
                    $this->fields->forget((string) $runOut);
                }
            }
        }

        return $kept;
    }
}
