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
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SecondFactorAgain;
use App\Contracts\RandomSource;
use App\Http\Middleware\ConfirmAndResume;
use App\Services\Api\RefusalsForPeople;
use App\Services\SignIn\SessionSignInStore;
use App\Services\SignIn\SignedInSession;
use App\Services\SignIn\SignInFlow;
use App\Support\Admin\ConfirmDialog;
use App\Support\Admin\ConfirmOutcome;
use App\Support\Admin\Face;
use App\Support\Admin\PendingProof;
use App\Support\Admin\ProofKind;
use App\Support\Api\ShownRefusal;
use App\Support\LocalPath;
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
 * fields are put back on the frontend's own server. A kept form never holds a sign-in secret: a form that
 * takes one asks its proof on its own page, and a refused call whose form holds one is shown refused and
 * kept nowhere. The dialog's own answer is taken off the request before any screen reads it, and is
 * never kept. A second press of Confirm finds the state marked and is answered as already sent, with no
 * call. A wrong answer draws the dialog again with the server's words and fresh options; the form still
 * waits. Who is signed in is asked before a kept form is taken: where the API cannot say, the form waits
 * on. Where the server says the browser is not signed in to the session that asked (`signInNeeded`), as
 * it does to a browser signed in before its handle was kept, whether at the answer or when the proof is
 * begun, the frontend's sign-in is ended, the form or page is kept across a new sign-in for the same
 * person only, and asked again at `/confirm/again`.
 *
 * The dialog of a form is drawn over the page the form was sent from, when the frontend opens that page
 * by its address; a form sent from a page that is itself the answer to a form, as the review of a role's
 * change is, is drawn over the page at the form's own address instead, and over the face's home when
 * there is none.
 *
 * A few forms wait at most, the oldest forgotten first, and one page beside them, a newer one replacing
 * the older. A form waits as long as its proof, or a while for the second factor, and one that has run
 * out is dropped from the store on every request through the browser's session ({@see prune()}).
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

    /** The session key of the dialog the next page draws, or the page being drawn now. */
    public const string DIALOG_KEY = 'freshProofs.dialog';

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

    /**
     * The fields of a sign-in secret a kept form never holds. A link's secret is not among them: it
     * reaches the frontend only in a landing page's query, which is never kept.
     *
     * @var list<string>
     */
    public const array SIGN_IN_SECRETS = ['password', 'passwordInUse', 'password_confirmation', 'current_password', 'recoveryCode', 'answer'];

    /** How many random bytes make a state. */
    private const int STATE_BYTES = 24;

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
     *                                       under the dialog, or the API's refusal to begin a proof.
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
        if (self::holdsASignInSecret($request) || ($request->isMethod('GET') && $this->dialogFor($request->getPathInfo()) !== null)) {
            return $refusal;
        }
        $asksProof = $proofFor !== null && ($kind === ProofKind::FreshProof || self::asksAProof($operationId));
        if (! $asksProof && $kind === ProofKind::FreshProof) {
            return $refusal;
        }
        $draft = $this->draft($operationId, $asksProof ? $proofFor : [], $request);
        $waitFor = $asksProof ? ProofKind::FreshProof : ProofKind::SecondFactor;
        $madeBefore = $asksProof && $kind === ProofKind::SecondFactor ? [...$trips, ProofKind::SecondFactor] : $trips;
        $state = $this->wait($draft, $waitFor, $madeBefore);
        if ($state instanceof ShownRefusal) {
            return $state->knownCode() === RefusalCode::SignInNeeded
                ? $this->signInAgainKeeping($draft->waitingFor($waitFor, null, $this->clock->now()->getTimestamp() + self::SECOND_FACTOR_WAIT_SECONDS, $madeBefore))
                : $state;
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
        if ($this->dialogFor($request->getPathInfo()) !== null) {
            return '#'.self::DIALOG_ID;
        }
        $state = $this->wait($this->draft('readPage', [], $request), ProofKind::SecondFactor, []);

        return is_string($state) ? '#'.self::DIALOG_ID : null;
    }

    /**
     * The dialog the page being drawn now shows, when one was asked for that page.
     *
     * @param  string  $path  The page's path.
     */
    public function dialogFor(string $path): ?ConfirmDialog
    {
        $stored = $this->session->get(self::DIALOG_KEY);
        $dialog = is_array($stored) ? ConfirmDialog::fromStored($stored) : null;

        return $dialog !== null && $dialog->shownAt === $path ? $dialog : null;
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

            return $outcome->knownCode() === RefusalCode::SignInNeeded ? $this->acrossSignIn($state) : $this->askAgain($state, $pending, $outcome);
        }

        return $this->given($state, $pending, $request);
    }

    /**
     * Say in the dialog that a link was sent for the proof waiting under a state, which is now opened in
     * this browser; the dialog then offers no other way.
     *
     * @param  string  $state  The state.
     * @return ?RedirectResponse To the page the dialog is drawn on; null when nothing waits under it for the person.
     */
    public function showLinkSent(string $state): ?RedirectResponse
    {
        $pending = $this->waitingUnder($state);
        if ($pending === null || $pending->kind !== ProofKind::FreshProof) {
            return null;
        }
        $shownAt = $this->drawnAt($pending);
        $this->session->flash(self::DIALOG_KEY, (new ConfirmDialog($state, $pending->kind, self::pathOf($shownAt), $this->sendTo($pending), $pending->isPage() ? 'POST' : $pending->method))->withLinkSent()->toArray());

        return new RedirectResponse($shownAt, 303);
    }

    /**
     * Keep a page that asks its own proof, for a proof whose emailed link was asked from it, so the page
     * the link opens has something to confirm: the press there gives the proof at `/confirm` and opens
     * the page again, where the person sends the change, which the proof given lets through. Only the
     * page's address and the proof's id are kept, never a field of its form, so nothing typed waits; it
     * waits as long as the proof, a newer page replacing it as any page does.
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
        ));

        return $state;
    }

    /**
     * The state a form or page waits under for a proof, for the person signed in now: where a proof's
     * link, opened in this browser, is sent on to.
     *
     * @param  string  $freshProofId  The proof's id, as the opened link names it.
     * @return ?string Null when nothing of theirs waits for it.
     */
    public function stateFor(string $freshProofId): ?string
    {
        foreach ($this->waiting() as $state => $stored) {
            $pending = is_array($stored) ? PendingProof::fromStored($stored) : null;
            if ($pending !== null && $pending->proofId === $freshProofId && $pending->belongsTo($this->person->id())) {
                return $state;
            }
        }

        return null;
    }

    /**
     * The form that waits under a state for the person signed in now, left waiting.
     *
     * @param  string  $state  The state.
     * @return ?PendingProof Null when nothing waits under it for them.
     */
    public function waitingUnder(string $state): ?PendingProof
    {
        $stored = $this->waiting()[$state] ?? null;
        $pending = is_array($stored) ? PendingProof::fromStored($stored) : null;

        return $pending !== null && $pending->belongsTo($this->person->id()) ? $pending : null;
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

        return new RedirectResponse($this->urls->route('signIn.start', ['returnTo' => $this->urls->route('confirm.again', [], false)]), 303);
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
     * Take the form kept while the person signed in again, and carry on with it: a page is opened again;
     * a form asks anew what it waited for, under a new state, and goes back to its page with the dialog.
     *
     * @return RedirectResponse|ShownRefusal|null Where the browser goes on to; the API's refusal to begin;
     *                                            null when nothing waits for the person signed in now.
     */
    public function afterSignIn(): RedirectResponse|ShownRefusal|null
    {
        $stored = $this->session->pull(self::AFTER_SIGN_IN_KEY);
        $pending = is_array($stored) ? PendingProof::fromStored($stored) : null;
        if ($pending === null || $pending->hasRunOut($this->clock->now()->getTimestamp()) || ! $pending->belongsTo($this->person->id())) {
            return null;
        }
        if ($pending->isPage()) {
            return new RedirectResponse($pending->pageAddress(), 303);
        }
        $state = $this->wait($pending, $pending->kind, $pending->madeBefore);

        return $state instanceof ShownRefusal ? $state : new RedirectResponse($this->drawnAt($pending), 303);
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
     * time it is remembered, and the form kept across a new sign-in. Run on every request through the
     * browser's session ({@see ConfirmAndResume}), so a kept form is gone at its end whether or not the
     * person comes back for it.
     */
    public function prune(): void
    {
        foreach ([self::SESSION_KEY, self::SENT_KEY] as $key) {
            $this->stored($key);
        }
        $across = $this->session->get(self::AFTER_SIGN_IN_KEY);
        if ($across === null) {
            return;
        }
        $pending = is_array($across) ? PendingProof::fromStored($across) : null;
        if ($pending === null || $pending->hasRunOut($this->clock->now()->getTimestamp())) {
            $this->session->forget(self::AFTER_SIGN_IN_KEY);
        }
    }

    /**
     * Begin what a form or page waits for at the API, keep it under a new state, and keep the dialog
     * for the page it is drawn on: for the next request after a form, for this one for a page.
     *
     * @param  PendingProof  $draft  The form or page.
     * @param  ProofKind  $kind  What it waits for.
     * @param  list<ProofKind>  $madeBefore  The dialogs it already went through.
     * @return string|ShownRefusal The state it waits under, or the API's refusal to begin.
     */
    private function wait(PendingProof $draft, ProofKind $kind, array $madeBefore): string|ShownRefusal
    {
        $waiting = $draft->waitingFor($kind, null, null, $madeBefore);
        $begun = $this->begin($waiting);
        if ($begun instanceof ShownRefusal) {
            return $begun;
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
     * Keep the dialog for the page it is drawn on.
     *
     * @param  string  $state  The state the form or page waits under.
     * @param  PendingProof  $pending  The form or page.
     * @param  BegunFreshProof|SecondFactorAgain  $begun  What the API answered.
     * @param  ?ShownRefusal  $error  The answer refused just now.
     */
    private function showDialog(string $state, PendingProof $pending, BegunFreshProof|SecondFactorAgain $begun, ?ShownRefusal $error): void
    {
        $dialog = ConfirmDialog::begun($state, $pending, self::pathOf($this->drawnAt($pending)), $this->sendTo($pending), $begun, $error)->toArray();
        if ($pending->isPage() && $error === null) {
            $this->session->now(self::DIALOG_KEY, $dialog);
        } else {
            $this->session->flash(self::DIALOG_KEY, $dialog);
        }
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
        if ($pending->kind === ProofKind::FreshProof && $way === 'emailedLink') {
            $byLink = $this->api->giveFreshProofByLink();
            if ($byLink instanceof Refusal) {
                return $this->refusals->forPerson($byLink, 'giveFreshProofByLink');
            }

            return $byLink->freshProofId === $pending->proofId
                ? true
                : new ShownRefusal(RefusalCode::LinkNotWorking->value, 'That link was for another action. Open the newest link we sent you, in this browser.');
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
     * Carry on once the answer is given: the browser's session id is replaced, as at each proof (SEC-19),
     * the form waits no more, and the store is written at once, so a request that dies after the sending
     * does not leave the form to be sent a second time. A page is opened again; a form's fields are put
     * back into the request.
     *
     * @param  string  $state  The state.
     * @param  PendingProof  $pending  The form or page.
     * @param  Request  $request  The answer, which becomes the form's sending.
     */
    private function given(string $state, PendingProof $pending, Request $request): PendingProof|RedirectResponse
    {
        $this->take($state);
        $this->session->regenerate(true);
        if ($pending->isPage()) {
            $this->session->flash(self::REOPENED_KEY, [
                'path' => $pending->path,
                'trips' => array_map(static fn (ProofKind $trip): string => $trip->value, $pending->tripsMade()),
            ]);
            SessionSignInStore::writeNow($this->session);

            return new RedirectResponse($pending->pageAddress(), 303);
        }
        SessionSignInStore::writeNow($this->session);
        $request->request->replace($pending->input);
        $request->attributes->set(self::RESUMED, true);
        $request->attributes->set(self::RESUMED_FROM, $pending->from);
        $request->attributes->set(self::RESUMED_TRIPS, $pending->tripsMade());

        return $pending;
    }

    /**
     * Draw the dialog again after a wrong answer, with the server's words and the proof begun again for
     * fresh options. Where the proof cannot be begun again, it has run out: the form waits no more, and
     * the page says why.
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
            $this->feedback->refused($begun);

            return new RedirectResponse($this->drawnAt($pending), 303);
        }
        $this->showDialog($state, $pending, $begun, $refused);

        return new RedirectResponse($this->drawnAt($pending), 303);
    }

    /**
     * The browser is not signed in at the server to the session that asked: the form waits no more
     * under its state and is kept for the same person across a new sign-in.
     *
     * @param  string  $state  The state.
     */
    private function acrossSignIn(string $state): ConfirmOutcome
    {
        $pending = $this->take($state);
        if ($pending !== null) {
            $this->session->put(self::AFTER_SIGN_IN_KEY, $pending->toArray());
        }

        return ConfirmOutcome::SignInAgain;
    }

    /**
     * Keep a form or page across a new sign-in, where the server would not begin its proof because the
     * browser is not signed in there to the session that asked, and send the browser to sign in again.
     *
     * @param  PendingProof  $pending  The form or page, waiting for what it asked, with nothing begun.
     */
    private function signInAgainKeeping(PendingProof $pending): RedirectResponse
    {
        $this->session->put(self::AFTER_SIGN_IN_KEY, $pending->toArray());

        return $this->signInAgain();
    }

    /**
     * Take the form that waits under a state, so it is sent once.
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
        unset($waiting[$state]);
        $this->session->put(self::SESSION_KEY, $waiting);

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
     * Keep a form or a page under a state: the oldest form forgotten past the most that may wait, and a
     * page replacing the page that waited before it.
     *
     * @param  string  $state  The state.
     * @param  PendingProof  $pending  The form or the page.
     */
    private function keep(string $state, PendingProof $pending): void
    {
        $waiting = $this->waiting();
        $waiting[$state] = $pending->toArray();
        $forms = [];
        $pages = [];
        foreach ($waiting as $waitingState => $entry) {
            if (is_array($entry) && ($entry['method'] ?? null) === 'GET') {
                $pages[$waitingState] = $entry;
            } else {
                $forms[$waitingState] = $entry;
            }
        }
        $this->session->put(self::SESSION_KEY, array_slice($forms, -self::MOST_WAITING, null, true) + array_slice($pages, -1, null, true));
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
     * Whether a form holds a sign-in secret, which is never kept.
     *
     * @param  Request  $request  The form.
     */
    private static function holdsASignInSecret(Request $request): bool
    {
        foreach (self::SIGN_IN_SECRETS as $name) {
            if ($request->request->has($name)) {
                return true;
            }
        }

        return false;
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
     * dialog is drawn: when the frontend does not open that address as a page, as for a page that is
     * itself the answer to a form, the page at the form's own address.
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

            return is_string($query) && $query !== '' ? $path.'?'.$query : $path;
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
        }

        return $kept;
    }
}
