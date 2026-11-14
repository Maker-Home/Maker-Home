<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RequestFreshProofRequest;
use App\Contracts\RandomSource;
use App\Http\Controllers\FreshProof\FinishFreshProof;
use App\Http\Controllers\FreshProof\ShowFreshProof;
use App\Http\Middleware\ResumeAfterFreshProof;
use App\Support\Admin\PendingProof;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * The frontend's half of a fresh proof (docs/design.md SEC-59, API-13). When the API answers an action
 * with `freshProofNeeded`, the screen asks here: the API is asked for a proof naming the operation and
 * its record, and the form the person sent is kept in the session store under a random state, with the
 * proof page the API named. The browser goes first to a page of the frontend's own that links to the
 * proof page ({@see ShowFreshProof}): the page's policy lets a form lead only to the frontend
 * (`form-action 'self'`), and a browser holds the redirects that follow a form to it as well. The
 * sign-in pages send the browser back to the frontend's return address with the state
 * ({@see FinishFreshProof}), where the kept form is taken, once, and offered to send again. The proof
 * counts on the server for that one call, so the second sending is the one that acts.
 *
 * What the person typed never goes back to the browser, a secret among it: the form offered again
 * carries only the state, under {@see STATE_FIELD}, and the kept fields are put back into that sending
 * on the frontend's own server ({@see ResumeAfterFreshProof}), once. A page that only reads, asked for
 * with GET, is opened again with its query instead, which holds no secret.
 *
 * The return address is one the frontend registers as a client, exactly (API-14). A few forms wait at
 * most, the oldest forgotten first, so the session store cannot be filled by asking again and again,
 * and a form waits only while the API holds the request for its proof open.
 */
final readonly class FreshProofs
{
    /** The session key the waiting forms are kept under, by state. */
    public const string SESSION_KEY = 'freshProofs.pending';

    /** The session key the forms offered again are kept under, by state, until they are sent. */
    public const string OFFERED_KEY = 'freshProofs.offered';

    /** The field the form offered again sends its state in. */
    public const string STATE_FIELD = '_freshProof';

    /** The request attribute that marks a form sent again after a proof. */
    public const string RESUMED = 'freshProofs.resumed';

    /** The request attribute that holds the page a form sent again after a proof was first sent from. */
    public const string RESUMED_FROM = 'freshProofs.resumedFrom';

    /** How many forms may wait at once. */
    public const int MOST_WAITING = 5;

    /** How many random bytes make a state. */
    private const int STATE_BYTES = 24;

    /**
     * @param  ApiClient  $api  The API, which gives the proof address.
     * @param  Session  $session  The browser's session, where the form waits.
     * @param  RandomSource  $random  Each state.
     * @param  UrlGenerator  $urls  The frontend's return address.
     * @param  ClockInterface  $clock  Whether a waiting form's proof has run out.
     */
    public function __construct(
        private ApiClient $api,
        private Session $session,
        private RandomSource $random,
        private UrlGenerator $urls,
        private ClockInterface $clock,
    ) {}

    /**
     * Ask for a proof for the action the request sent, and keep the request's form.
     *
     * @param  string  $operationId  The operation that asked for the proof.
     * @param  array<string, string>  $pathParameters  Its path parameters, by name, which name the record.
     * @param  Request  $request  The form the person sent, or the page they asked for.
     * @return string|Refusal The state the form waits under, or the API's refusal.
     */
    public function ask(string $operationId, array $pathParameters, Request $request): string|Refusal
    {
        $state = rtrim(strtr(base64_encode($this->random->bytes(self::STATE_BYTES)), '+/', '-_'), '=');
        $asked = $this->api->requestFreshProof(new RequestFreshProofRequest(
            $operationId,
            $pathParameters,
            $this->urls->route('freshProof.return'),
            $state,
        ));
        if ($asked instanceof Refusal) {
            return $asked;
        }
        $input = $request->isMethod('GET') ? $request->query->all() : $request->request->all();
        unset($input['_token'], $input['_method']);
        $waiting = $this->waiting();
        $waiting[$state] = (new PendingProof($operationId, $request->method(), $request->getPathInfo(), $input, $asked->proofAddress, $asked->expiresAt->getTimestamp(), $this->formPage()))->toArray();
        $this->session->put(self::SESSION_KEY, array_slice($waiting, -self::MOST_WAITING, null, true));

        return $state;
    }

    /**
     * The form that waits under a state, left waiting.
     *
     * @param  string  $state  The state.
     * @return ?PendingProof Null when nothing waits under it, or its proof has run out.
     */
    public function waitingUnder(string $state): ?PendingProof
    {
        $stored = $this->waiting()[$state] ?? null;
        $pending = is_array($stored) ? PendingProof::fromStored($stored) : null;

        return $pending === null || $pending->hasRunOut($this->clock->now()->getTimestamp()) ? null : $pending;
    }

    /**
     * Take the form that waits under a state, so it is offered once.
     *
     * @param  string  $state  The state the browser came back with.
     * @return ?PendingProof Null when nothing waits under it.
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
     * Offer the form that waits under a state to send again: it is taken from the waiting forms, so it is
     * offered once, and kept until the sending that carries the state.
     *
     * @param  string  $state  The state the browser came back with.
     * @return ?PendingProof Null when nothing waits under it, or its proof has run out; either way it
     *                       waits no more.
     */
    public function offer(string $state): ?PendingProof
    {
        $pending = $this->take($state);
        if ($pending === null || $pending->hasRunOut($this->clock->now()->getTimestamp())) {
            return null;
        }
        if ($pending->method === 'GET') {
            return $pending;
        }
        $offered = $this->stored(self::OFFERED_KEY);
        $offered[$state] = $pending->toArray();
        $this->session->put(self::OFFERED_KEY, array_slice($offered, -self::MOST_WAITING, null, true));

        return $pending;
    }

    /**
     * Put the fields kept for a form offered again back into its sending, once: the sending names the
     * state, and is the same method to the same path.
     *
     * @param  Request  $request  The sending, with the state in {@see STATE_FIELD}.
     * @return bool Whether a form offered under that state was put back; false for a state offered for
     *              no form, one already sent, or a sending to another path.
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
        if ($pending === null || $pending->method !== $request->method() || $pending->path !== $request->getPathInfo()) {
            return false;
        }
        $request->request->replace($pending->input);
        $request->attributes->set(self::RESUMED, true);
        $request->attributes->set(self::RESUMED_FROM, $pending->from);

        return true;
    }

    /**
     * The page a form sent again after a proof was first sent from, which a refusal goes back to: the
     * browser's previous page is by then the frontend's finish page, which offers nothing a second time.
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
     * Whether a request is a form sent again after a proof was given, so a screen does not send the
     * person round for another.
     *
     * @param  Request  $request  The request.
     */
    public static function wasResumed(Request $request): bool
    {
        return $request->attributes->get(self::RESUMED) === true;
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
     * The forms that wait, by state.
     *
     * @return array<string, mixed>
     */
    private function waiting(): array
    {
        return $this->stored(self::SESSION_KEY);
    }

    /**
     * The forms kept under a session key, by state.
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
        $waiting = [];
        foreach ($stored as $state => $pending) {
            $waiting[(string) $state] = $pending;
        }

        return $waiting;
    }
}
