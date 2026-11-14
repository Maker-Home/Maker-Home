<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RequestFreshProofRequest;
use App\Contracts\RandomSource;
use App\Http\Controllers\FreshProof\FinishFreshProof;
use App\Http\Controllers\FreshProof\ShowFreshProof;
use App\Http\Middleware\ResumeAfterFreshProof;
use App\Services\Api\RefusalsForPeople;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Admin\Face;
use App\Support\Admin\PendingProof;
use App\Support\Admin\ProofKind;
use App\Support\Api\ShownRefusal;
use App\Support\FrontendWiring;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * The frontend's one round trip to the server's sign-in pages and back, for the two refusals a person
 * answers there (docs/design.md SEC-59, SEC-21, API-13): `freshProofNeeded`, a fresh proof for one
 * operation and one record, and `secondFactorNeeded`, the second factor again once a role's powers
 * have lapsed. {@see roundTrip()} is the one place that decides, for every screen, whether a refused
 * call sends the person round or is shown as refused.
 *
 * For a fresh proof the API is asked for a proof naming the operation and its record. For the second
 * factor the server's own address for it is used (`/signIn/secondFactor/again`, R127), with the
 * frontend's client id, its return address and the state. Either way the form the person sent, or the
 * page they asked for, is kept in the session store under a random state, and the browser goes first to
 * a page of the frontend's own that links to the server's page ({@see ShowFreshProof}): the page's
 * policy lets a form lead only to the frontend (`form-action 'self'`), and a browser holds the redirects
 * that follow a form to it as well. The sign-in pages send the browser back to the frontend's one return
 * address with the state ({@see FinishFreshProof}), where a kept form is taken, once, and offered to send
 * again, and a kept page is opened again. A call still refused for the same reason after that is shown
 * as refused, and never sent round again. A call refused for the other reason is sent round once for it:
 * once the second factor is given, an operation that also asks a fresh proof asks it then. The form or
 * page carries the trips it has made ({@see PendingProof::tripsMade()}), on the request it is sent again
 * as and on the page opened again, so each trip is made once.
 *
 * What the person typed never goes back to the browser, a secret among it: the form offered again
 * carries only the state, under {@see STATE_FIELD}, and the kept fields are put back into that sending
 * on the frontend's own server ({@see ResumeAfterFreshProof}), once. A page that only reads is opened
 * again with its query instead, which holds no secret.
 *
 * The return address is one the frontend registers as a client, exactly (API-14). A few forms wait at
 * most, the oldest forgotten first, so the session store cannot be filled by asking again and again,
 * and one page waits beside them, a newer one replacing the older, so pages refused while a person's
 * powers have lapsed never push out a form they typed. A form waits only while the API holds the request
 * for its proof open, or a while for the second factor, and one that has run out is dropped from the
 * store on every request through the browser's session ({@see prune()}), the form kept across a new
 * sign-in among them. A kept form names the person who sent it and is offered to nobody else. Once a form
 * is sent again the session is written at once, so a request that dies after the sending does not leave
 * the form to be offered and sent a second time.
 */
final readonly class FreshProofs
{
    /** The session key the waiting forms are kept under, by state. */
    public const string SESSION_KEY = 'freshProofs.pending';

    /** The session key the forms offered again are kept under, by state, until they are sent. */
    public const string OFFERED_KEY = 'freshProofs.offered';

    /** The session key of the states whose forms were sent again, so a second press is told so. */
    public const string SENT_KEY = 'freshProofs.sent';

    /** The session key of a form kept while the person signs in again (`error=signInNeeded`). */
    public const string AFTER_SIGN_IN_KEY = 'freshProofs.afterSignIn';

    /** The flashed key that names the page opened again after a round trip, by its path, with the trips it made. */
    public const string REOPENED_KEY = 'freshProofs.reopened';

    /** The flashed key that says a refusal came straight after a round trip, so it offers none again. */
    public const string REFUSED_AGAIN_KEY = 'freshProofs.refusedAgain';

    /** The field the form offered again sends its state in. */
    public const string STATE_FIELD = '_freshProof';

    /** The request attribute that marks a form sent again after a round trip. */
    public const string RESUMED = 'freshProofs.resumed';

    /** The request attribute that holds the page a form sent again after a round trip was first sent from. */
    public const string RESUMED_FROM = 'freshProofs.resumedFrom';

    /** The request attribute that holds the trips a form sent again has made. */
    public const string RESUMED_TRIPS = 'freshProofs.resumedTrips';

    /** The server's address where a signed-in person gives the second factor again (R127). */
    public const string SECOND_FACTOR_AGAIN_PATH = '/signIn/secondFactor/again';

    /** How long a form waits for the second factor, in seconds. */
    public const int SECOND_FACTOR_WAIT_SECONDS = 900;

    /** How many forms may wait at once, beside one page. */
    public const int MOST_WAITING = 5;

    /** How many random bytes make a state. */
    private const int STATE_BYTES = 24;

    /**
     * @param  ApiClient  $api  The API, which gives the proof address.
     * @param  Session  $session  The browser's session, where the form waits.
     * @param  RandomSource  $random  Each state.
     * @param  UrlGenerator  $urls  The frontend's return address and its own pages.
     * @param  ClockInterface  $clock  Whether a waiting form has run out.
     * @param  CurrentPerson  $person  Who is signed in, whom a kept form belongs to.
     * @param  FrontendWiring  $wiring  The sign-in pages' address and the frontend's client id.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     */
    public function __construct(
        private ApiClient $api,
        private Session $session,
        private RandomSource $random,
        private UrlGenerator $urls,
        private ClockInterface $clock,
        private CurrentPerson $person,
        private FrontendWiring $wiring,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * What a refused call leads to, for every screen: the round trip to the server's sign-in pages, or
     * the refusal shown. A call refused `freshProofNeeded`, for an operation that names its record, sends
     * the person to give the proof; one refused `secondFactorNeeded` sends them to give the second factor
     * again. A request that is itself the form sent again, or the page opened again, after a round trip of
     * the same kind is never sent round again: the refusal is shown, and it says so to the page drawn next.
     * After a trip of the other kind it is sent round, carrying the trip it made.
     *
     * @param  ShownRefusal  $refusal  The API's refusal, as a page shows it.
     * @param  string  $operationId  The operation that refused.
     * @param  ?array<string, string>  $proofFor  Its path parameters by name, which name the record a fresh
     *                                            proof is for; null for an operation that never asks one.
     * @param  Request  $request  The form the person sent, or the page they asked for.
     * @return RedirectResponse|ShownRefusal To the frontend's page that leads to the server's, or the
     *                                       refusal to show: the call's own, or the API's refusal to ask
     *                                       for a proof.
     */
    public function roundTrip(ShownRefusal $refusal, string $operationId, ?array $proofFor, Request $request): RedirectResponse|ShownRefusal
    {
        $code = $refusal->knownCode();
        if ($code !== RefusalCode::FreshProofNeeded && $code !== RefusalCode::SecondFactorNeeded) {
            return $refusal;
        }
        $kind = $code === RefusalCode::SecondFactorNeeded ? ProofKind::SecondFactor : ProofKind::FreshProof;
        if (in_array($kind, self::tripsMadeFor($request), true)) {
            $this->session->flash(self::REFUSED_AGAIN_KEY, true);

            return $refusal;
        }
        if ($kind === ProofKind::SecondFactor) {
            return $this->toPage($this->keepForSecondFactor($operationId, $request));
        }
        if ($proofFor === null) {
            return $refusal;
        }
        $state = $this->ask($operationId, $proofFor, $request);

        return is_string($state) ? $this->toPage($state) : $this->refusals->forPerson($state, 'requestFreshProof');
    }

    /**
     * The way on from a page shown with a refusal: for `secondFactorNeeded` on a page, the page is kept
     * and the frontend's page that leads to the second factor is answered. Nothing for any other refusal,
     * for a form's refusal shown on the page it came back to, or straight after a trip for the second factor.
     *
     * @param  ShownRefusal  $refusal  The refusal the page shows.
     * @param  Request  $request  The page's request.
     * @return ?string The frontend's address to follow; null when there is no way on but signing in again.
     */
    public function wayOn(ShownRefusal $refusal, Request $request): ?string
    {
        if ($refusal->knownCode() !== RefusalCode::SecondFactorNeeded || ! $request->isMethod('GET')
            || in_array(ProofKind::SecondFactor, self::tripsMadeFor($request), true) || $this->session->get(self::REFUSED_AGAIN_KEY) === true) {
            return null;
        }

        return $this->urls->route('freshProof.show', ['state' => $this->keepForSecondFactor('readPage', $request)]);
    }

    /**
     * Ask the API for a proof for the action the request sent, and keep the request's form.
     *
     * @param  string  $operationId  The operation that asked for the proof.
     * @param  array<string, string>  $pathParameters  Its path parameters, by name, which name the record.
     * @param  Request  $request  The form the person sent, or the page they asked for.
     * @return string|Refusal The state the form waits under, or the API's refusal.
     */
    public function ask(string $operationId, array $pathParameters, Request $request): string|Refusal
    {
        $state = $this->newState();
        $asked = $this->api->requestFreshProof(new RequestFreshProofRequest($operationId, $pathParameters, $this->returnAddress(), $state));
        if ($asked instanceof Refusal) {
            return $asked;
        }
        $this->keep($state, new PendingProof(
            $operationId,
            $request->method(),
            $request->getPathInfo(),
            self::inputOf($request),
            $asked->proofAddress,
            $asked->expiresAt->getTimestamp(),
            self::resumedFrom($request) ?? $this->formPage(),
            $pathParameters,
            $this->person->id(),
            ProofKind::FreshProof,
            self::tripsMadeFor($request),
        ));

        return $state;
    }

    /**
     * Keep the request's form, or its page, while the person gives the second factor again.
     *
     * @param  string  $operationId  The operation that was refused.
     * @param  Request  $request  The form the person sent, or the page they asked for.
     * @return string The state it waits under.
     */
    public function keepForSecondFactor(string $operationId, Request $request): string
    {
        $state = $this->newState();
        $address = $this->wiring->signInUrl().self::SECOND_FACTOR_AGAIN_PATH.'?'.http_build_query([
            'client' => $this->wiring->clientId(),
            'returnAddress' => $this->returnAddress(),
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
        $this->keep($state, new PendingProof(
            $operationId,
            $request->method(),
            $request->getPathInfo(),
            self::inputOf($request),
            $address,
            $this->clock->now()->getTimestamp() + self::SECOND_FACTOR_WAIT_SECONDS,
            $request->isMethod('GET') ? null : (self::resumedFrom($request) ?? $this->formPage()),
            [],
            $this->person->id(),
            ProofKind::SecondFactor,
            self::tripsMadeFor($request),
        ));

        return $state;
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
     * Take the form that waits under a state, so it is offered once.
     *
     * @param  string  $state  The state the browser came back with.
     * @return ?PendingProof Null when nothing waits under it, or it has run out; either way it waits no more.
     */
    public function take(string $state): ?PendingProof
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
     * Offer the form that waits under a state to send again, to the person who sent it: it is taken from
     * the waiting forms, so it is offered once, and kept until the sending that carries the state. A page
     * is answered to be opened again, and the next request is told it is that page.
     *
     * @param  string  $state  The state the browser came back with.
     * @return ?PendingProof Null when nothing waits under it for the person signed in now; either way it
     *                       waits no more.
     */
    public function offer(string $state): ?PendingProof
    {
        $pending = $this->take($state);
        if ($pending === null || ! $pending->belongsTo($this->person->id())) {
            return null;
        }
        $this->putOffered($state, $pending);

        return $pending;
    }

    /**
     * Put the fields kept for a form offered again back into its sending, once: the sending names the
     * state, is the same method to the same path, comes from the person who sent it, and has not run out.
     * That it was sent is written to the session store at once.
     *
     * @param  Request  $request  The sending, with the state in {@see STATE_FIELD}.
     * @return bool Whether a form offered under that state was put back.
     */
    public function resume(Request $request): bool
    {
        $state = $request->request->get(self::STATE_FIELD);
        $offered = $this->stored(self::OFFERED_KEY);
        if (! is_string($state) || ! array_key_exists($state, $offered)) {
            return false;
        }
        $pending = is_array($offered[$state]) ? PendingProof::fromStored($offered[$state]) : null;
        unset($offered[$state]);
        $this->session->put(self::OFFERED_KEY, $offered);
        if ($pending === null || $pending->method !== $request->method() || $pending->path !== $request->getPathInfo() || ! $pending->belongsTo($this->person->id())) {
            return false;
        }
        $sent = $this->stored(self::SENT_KEY);
        $sent[$state] = $this->clock->now()->getTimestamp() + self::SECOND_FACTOR_WAIT_SECONDS;
        $this->session->put(self::SENT_KEY, array_slice($sent, -self::MOST_WAITING, null, true));
        $request->request->replace($pending->input);
        $request->attributes->set(self::RESUMED, true);
        $request->attributes->set(self::RESUMED_FROM, $pending->from);
        $request->attributes->set(self::RESUMED_TRIPS, $pending->tripsMade());
        SessionSignInStore::writeNow($this->session);

        return true;
    }

    /**
     * Whether the form offered under a state was already sent again: a second press of Finish.
     *
     * @param  string  $state  The state the sending carried.
     */
    public function wasSent(string $state): bool
    {
        return array_key_exists($state, $this->stored(self::SENT_KEY));
    }

    /**
     * Keep a form while the person signs in again, after the server said the browser was not signed in
     * there to the session that asked (`error=signInNeeded`). It is offered again after the sign-in only
     * to the person who sent it, and is dropped at its end like any waiting form ({@see prune()}).
     *
     * @param  PendingProof  $pending  The form, as it waited.
     */
    public function keepAcrossSignIn(PendingProof $pending): void
    {
        $this->session->put(self::AFTER_SIGN_IN_KEY, $pending->toArray());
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
     * Take the form kept while the person signed in again, and carry on with it: a page, or a form that
     * waited for the second factor, which a new sign-in has given, waits under a new state and goes
     * straight to the return address, where it is opened or offered again as after any round trip; a
     * form that waited for a fresh proof waits under a new state for a new one.
     *
     * @return RedirectResponse|ShownRefusal|null Where the browser goes on to; the API's refusal to ask for
     *                                            a proof; null when nothing waits for the person signed in now.
     */
    public function afterSignIn(): RedirectResponse|ShownRefusal|null
    {
        $stored = $this->session->pull(self::AFTER_SIGN_IN_KEY);
        $pending = is_array($stored) ? PendingProof::fromStored($stored) : null;
        if ($pending === null || $pending->hasRunOut($this->clock->now()->getTimestamp()) || ! $pending->belongsTo($this->person->id())) {
            return null;
        }
        $state = $this->newState();
        if ($pending->method === 'GET' || $pending->kind === ProofKind::SecondFactor) {
            $this->keep($state, $pending);

            return new RedirectResponse($this->urls->route('freshProof.return', ['state' => $state]), 303);
        }
        $asked = $this->api->requestFreshProof(new RequestFreshProofRequest($pending->operationId, $pending->pathParameters, $this->returnAddress(), $state));
        if ($asked instanceof Refusal) {
            return $this->refusals->forPerson($asked, 'requestFreshProof');
        }
        $this->keep($state, new PendingProof($pending->operationId, $pending->method, $pending->path, $pending->input, $asked->proofAddress, $asked->expiresAt->getTimestamp(), $pending->from, $pending->pathParameters, $pending->personId, ProofKind::FreshProof, $pending->madeBefore));

        return $this->toPage($state);
    }

    /**
     * The page a form sent again after a round trip was first sent from, which a refusal goes back to:
     * the browser's previous page is by then the frontend's finish page, which offers nothing a second time.
     *
     * @param  Request  $request  The request.
     * @return ?string Its path and query; null for a request that is not a form sent again, or whose page
     *                 the browser did not say.
     */
    public static function resumedFrom(Request $request): ?string
    {
        $from = $request->attributes->get(self::RESUMED_FROM);

        return is_string($from) ? $from : null;
    }

    /**
     * Whether a request is a form sent again, or a page opened again, after a round trip to the sign-in
     * pages, so a screen does not send the person round for another.
     *
     * @param  Request  $request  The request.
     */
    public static function wasResumed(Request $request): bool
    {
        return self::tripsMadeFor($request) !== [];
    }

    /**
     * The trips a request has made to the sign-in pages, when it is a form sent again or a page opened
     * again after one.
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
     * Drop from the session store whatever has run out: a waiting form or page, a form offered again, a
     * sent state past the time it is remembered, and the form kept across a new sign-in. Run on every
     * request through the browser's session ({@see ResumeAfterFreshProof}), so a kept form, a typed secret
     * among it, is gone at its end whether or not the person comes back for it.
     */
    public function prune(): void
    {
        foreach ([self::SESSION_KEY, self::OFFERED_KEY, self::SENT_KEY] as $key) {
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
     * Offer a form to send again under a state, or answer that a page is opened again.
     *
     * @param  string  $state  The state.
     * @param  PendingProof  $pending  The form or the page.
     */
    private function putOffered(string $state, PendingProof $pending): void
    {
        if ($pending->method === 'GET') {
            $this->session->flash(self::REOPENED_KEY, [
                'path' => $pending->path,
                'trips' => array_map(static fn (ProofKind $trip): string => $trip->value, $pending->tripsMade()),
            ]);

            return;
        }
        $offered = $this->stored(self::OFFERED_KEY);
        $offered[$state] = $pending->toArray();
        $this->session->put(self::OFFERED_KEY, array_slice($offered, -self::MOST_WAITING, null, true));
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
     * To the frontend's page that leads to the server's, for a state.
     *
     * @param  string  $state  The state.
     */
    private function toPage(string $state): RedirectResponse
    {
        return new RedirectResponse($this->urls->route('freshProof.show', ['state' => $state]), 303);
    }

    /**
     * A new random state.
     */
    private function newState(): string
    {
        return rtrim(strtr(base64_encode($this->random->bytes(self::STATE_BYTES)), '+/', '-_'), '=');
    }

    /**
     * The frontend's one return address from the sign-in pages, which it registers as a client, exactly.
     */
    private function returnAddress(): string
    {
        return $this->urls->route('freshProof.return');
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
     * The page the form being sent now was sent from, as its path and query on the frontend.
     *
     * @return ?string Null when it is not a path on the frontend; Laravel's own fallback is its home.
     */
    private function formPage(): ?string
    {
        $previous = $this->urls->previous();
        $path = parse_url($previous, PHP_URL_PATH);
        if (! is_string($path) || ! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }
        $query = parse_url($previous, PHP_URL_QUERY);

        return is_string($query) && $query !== '' ? $path.'?'.$query : $path;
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
