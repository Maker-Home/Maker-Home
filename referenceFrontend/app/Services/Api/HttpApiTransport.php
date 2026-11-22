<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\ApiClient\ApiTransport;
use App\ApiClient\RefusalCode;
use App\Contracts\AccessTokens;
use App\Enums\SignInRefusal;
use App\Http\Middleware\StartBrowserSession;
use App\Http\Middleware\TraceRequest;
use App\Support\Api\AddressFacts;
use App\Support\FrontendWiring;
use App\Support\QuietReadStop;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository;
use Psr\Log\LoggerInterface;

/**
 * How the generated client reaches the API: over Laravel's HTTP client, to the API's address
 * (docs/design.md API-17, SEC-54, LOG-2).
 *
 * Every call carries the frontend's own key (`MH-Integration-Key`), the signed-in person's token when
 * there is one (`Authorization: Bearer`), the address of the person it is calling for
 * (`MH-Caller-Address`, from {@see CallerAddress}) and the id of the request it serves
 * (`MH-Request-Id`), so the server's log lines and the frontend's are found together.
 *
 * Whatever goes wrong comes back as an answer the client can read, so a page always gets a refusal it
 * can show and never an exception for a server that is down: a call that cannot be made at all is
 * answered as `unavailable`, and a failure that is not the API's envelope (a web server's error page)
 * as `unexpected`, each with the reason in the log. A redirect is never followed, so the key and the
 * token reach only the API's own address (SEC-65): it is answered as `unexpected`, with its status in
 * the log. An error status whose body was cut off is read by its status alone, as such a failure. A call
 * that cannot be sent at all, a form's field that is not UTF-8 or an idempotency key holding a control
 * character, is answered as `malformed` and not made.
 *
 * A call to an operation that only a first-party frontend may call is marked so by the generated client,
 * with the marker `MH-First-Party` among its headers, and one that is made with the frontend's key alone
 * with `MH-Key-Only` (D199). Neither marker is sent. A first-party call also carries the browser's handle
 * (`MH-Browser-Session`, from {@see BrowserHandle}) where the browser has one, what the browser says it
 * is (`MH-Caller-Device`, cut to 200 characters), and the frontend's own address the browser used
 * (`MH-Frontend-Origin`, from MH_FRONTEND_ADDRESSES and never from the request's Host); and the handle
 * its answer gives, refusal or not, is kept in the holder in place of the old one. No other call carries
 * any of the three, nor reads the handle off its answer. A key-only call carries no token, whoever is
 * signed in, and nothing about the person's token is asked or renewed for it.
 *
 * What a call sends is marked sensitive, so a trace of a failure never shows a password, a code or a
 * token passed through here (LOG-3).
 *
 * Every call keeps to the request's one deadline ({@see RequestDeadline}), so a slow API cannot keep a
 * request running past the web server's limit and past the lock on the browser's session. A read's wait
 * is cut to the time left, and once too little is left it is answered as `unavailable` without being
 * made. A write (any method but GET) is never cut short: it waits its whole wait, which is longer than
 * the server lets a request run (config/frontend.php), and it is made only while the request has that
 * long left, and otherwise answered as `unavailable` without being made. A write that was sent and not
 * answered (cut off after it left, or answered by a web server's error page in place of the API's) may
 * have been done, so it is never answered as `unavailable`, whose words say to try again: it is answered
 * as `unexpected`, status 504, in words that say it may have gone through and to look before sending it
 * again (API-4, R128). Only a failure to connect at all proves a write was never sent.
 *
 * A person signed in whose token cannot be sent now (it has ended and cannot be renewed yet) is answered
 * `unavailable` the same way, never sent as nobody; and once their sign-in has ended during this
 * request, every later call of the request is answered `noCredential` without being made, so nothing
 * they sent reaches the API as nobody (SEC-21, API-17).
 *
 * An answer of `noCredential` to a call made with a token ends nothing by itself: the API gives it for a
 * token the server has ended and also for the frontend's own key refused. A renewal is asked for
 * ({@see AccessTokens::notTaken()}). Given a new token, the call is made once more with it, which is safe
 * because the API identifies its caller before anything else, so the refused call did nothing. Refused
 * at the token address, the sign-in has ended there and here, and the answer goes to the page as it is.
 * Anything else (the token address refused the frontend's own credentials, could not be reached, or was
 * asked already in this request) keeps the sign-in, and the call is answered as `unavailable` (SEC-21,
 * API-17).
 *
 * A quiet read, a part of a page reading itself again ({@see StartBrowserSession::isQuietRead()}), is no
 * person's use of the sign-in (SEC-21): each of its calls carries `MH-Read-Again: 1`, which the API counts
 * as no use of the session, and sends the token held as it is ({@see AccessTokens::held()}), never
 * renewed. A read that can no longer read starts nothing: where no token can be sent, the call is answered
 * `unavailable` without being made; an answer of `noCredential` asks no renewal, so nothing is renewed and
 * nothing signs out; and with `secondFactorNeeded` or `reauthenticationNeeded` it goes no further. Each
 * notes the stop ({@see QuietReadStop}), and every later call of the request is answered `unavailable`
 * without being made.
 *
 * A call that carries a key for the browser ({@see withCallerKey()}, docs/design.md HW-13), the key of the
 * hardware that this browser is or a key pasted on its set-up page to be checked, carries the frontend's
 * own key, the carried key in `MH-Caller-Key`, the browser's address from the same {@see CallerAddress}
 * as every call, and the request's id; never a person's token, whoever is signed in through the browser,
 * and none of the first-party headers, the browser's handle among them. The carried key is marked
 * sensitive wherever it passes, as the token is.
 */
final readonly class HttpApiTransport implements ApiTransport
{
    /** How long a read may take at most, in seconds, before the request's deadline cuts it shorter. */
    public const int TIMEOUT = 15;

    /** The only method that is not a write. */
    private const string READ_METHOD = 'GET';

    /** The header the frontend's key travels in. */
    public const string KEY_HEADER = 'MH-Integration-Key';

    /** The header the person's address is stated in. */
    public const string ADDRESS_HEADER = 'MH-Caller-Address';

    /** The marker among an operation's headers that the operation is first-party only. It is not sent. */
    public const string FIRST_PARTY_MARKER = 'MH-First-Party';

    /** The marker among an operation's headers that it is called with the key alone. It is not sent. */
    public const string KEY_ONLY_MARKER = 'MH-Key-Only';

    /** The header the browser's handle travels in, on a first-party call and on its answer. */
    public const string BROWSER_HEADER = 'MH-Browser-Session';

    /** The header what the browser says it is travels in, on a first-party call. */
    public const string DEVICE_HEADER = 'MH-Caller-Device';

    /** The header the frontend's own address is stated in, on a first-party call. */
    public const string ORIGIN_HEADER = 'MH-Frontend-Origin';

    /** The header a key the frontend carries for the browser travels in, beside the frontend's own (HW-13). */
    public const string CALLER_KEY_HEADER = 'MH-Caller-Key';

    /** The header that marks a call no person asked for, a part of a page reading itself again (SEC-21). */
    public const string READ_AGAIN_HEADER = 'MH-Read-Again';

    /**
     * The API's refusals that stop a quiet read, since answering them would start something.
     *
     * @var list<string>
     */
    private const array STOPS_A_QUIET_READ = [RefusalCode::NoCredential->value, RefusalCode::SecondFactorNeeded->value, RefusalCode::ReauthenticationNeeded->value];

    /** The most characters of what the browser says it is that are sent. */
    public const int DEVICE_MOST = 200;

    /**
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  FrontendWiring  $wiring  The API's address and the frontend's key.
     * @param  AccessTokens  $tokens  The signed-in person's token.
     * @param  CallerAddress  $addresses  The function for the person's address.
     * @param  Request  $request  The request to the frontend that the call serves.
     * @param  Repository  $context  Laravel's context, which holds the request's id.
     * @param  LoggerInterface  $log  Where a failed call is told.
     * @param  RequestDeadline  $deadline  The deadline of the request's calls.
     * @param  int  $writeWait  How long a write waits for its answer, in seconds: longer than the server
     *                          lets a request run.
     * @param  BrowserHandle  $handle  The browser's handle, sent on a first-party call and replaced by
     *                                 the one its answer gives.
     * @param  ?string  $callerKey  The key the calls carry for the browser, sent in place of any
     *                              person's token; null for the calls of a person or of nobody.
     */
    public function __construct(
        private Factory $http,
        private FrontendWiring $wiring,
        private AccessTokens $tokens,
        private CallerAddress $addresses,
        private Request $request,
        private Repository $context,
        private LoggerInterface $log,
        private RequestDeadline $deadline,
        private int $writeWait,
        private BrowserHandle $handle,
        #[\SensitiveParameter] private ?string $callerKey = null,
    ) {}

    /**
     * The same transport, for the same request, sending other tokens than the signed-in person's: a page
     * opened from a link calls with the link's token and never the person's (App\Services\Links\LinkApi,
     * decision 57 of the phase 2 plan).
     *
     * @param  AccessTokens  $tokens  The tokens to send in their place.
     */
    public function withTokens(AccessTokens $tokens): self
    {
        return new self($this->http, $this->wiring, $tokens, $this->addresses, $this->request, $this->context, $this->log, $this->deadline, $this->writeWait, $this->handle, $this->callerKey);
    }

    /**
     * The same transport, for the same request, carrying a key for the browser (HW-13): each call carries
     * that key beside the frontend's own, and never a person's token.
     *
     * @param  string  $key  The key: the hardware's, as the frontend keeps it (App\Support\Hardware\HardwareKeys), or one pasted to be checked.
     */
    public function withCallerKey(#[\SensitiveParameter] string $key): self
    {
        return new self($this->http, $this->wiring, $this->tokens, $this->addresses, $this->request, $this->context, $this->log, $this->deadline, $this->writeWait, $this->handle, $key);
    }

    /**
     * Send one call and give back its answer, whatever its status.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  array<string, string>  $query  The query's fields.
     * @param  array<string, mixed>|string|null  $body  A JSON body as its fields, an opaque body as its bytes, or null for none.
     * @param  array<string, string>  $headers  The headers the operation takes, such as Idempotency-Key,
     *                                          with the markers of a first-party or a key-only call.
     *
     * @throws \RuntimeException When the API's address, the frontend's key or, for a first-party call,
     *                           the frontend's own addresses are not set.
     */
    #[\Override]
    public function send(string $method, string $path, array $query, #[\SensitiveParameter] array|string|null $body, array $headers): Response
    {
        $firstParty = array_key_exists(self::FIRST_PARTY_MARKER, $headers);
        $keyOnly = array_key_exists(self::KEY_ONLY_MARKER, $headers);
        unset($headers[self::FIRST_PARTY_MARKER], $headers[self::KEY_ONLY_MARKER]);
        $unsendable = self::unsendable($body, $headers);
        if ($unsendable !== null) {
            $this->log->info('A call held what cannot be sent, so it is not made', ['method' => $method, 'path' => $path, 'field' => $unsendable]);

            return self::envelope(400, RefusalCode::Malformed, 'Some of what was entered cannot be sent: it holds characters that are not text. Look at what you typed, and send it again.');
        }
        $quiet = StartBrowserSession::isQuietRead($this->request);
        if ($quiet && QuietReadStop::isNoted($this->request)) {
            return self::unavailable();
        }
        if ($this->callerKey !== null) {
            return $this->attempt($method, $path, $query, $body, $headers, null, false, $quiet);
        }
        if ($keyOnly) {
            return $this->attempt($method, $path, $query, $body, $headers, null, $firstParty, $quiet);
        }
        if ($quiet) {
            return $this->sendQuietly($method, $path, $query, $body, $headers, $firstParty);
        }
        $token = $this->tokens->current();
        if ($token === SignInRefusal::Refused) {
            $this->log->info('The sign-in ended earlier in this request, so the call is not made as nobody', ['method' => $method, 'path' => $path]);

            return self::envelope(401, RefusalCode::NoCredential, SignInRefusal::Refused->message());
        }
        if ($token instanceof SignInRefusal) {
            $this->log->warning('No token can be sent for the person signed in until it is renewed, so the call is not made', ['method' => $method, 'path' => $path]);

            return self::unavailable();
        }
        $answer = $this->attempt($method, $path, $query, $body, $headers, $token, $firstParty);
        if ($token === null || self::envelopeCode($answer) !== RefusalCode::NoCredential->value) {
            return $answer;
        }
        $renewed = $this->tokens->notTaken();
        if ($renewed === SignInRefusal::Refused) {
            return $answer;
        }
        if (is_string($renewed)) {
            $again = $this->attempt($method, $path, $query, $body, $headers, $renewed, $firstParty);
            if (self::envelopeCode($again) !== RefusalCode::NoCredential->value) {
                return $again;
            }
        }
        $this->log->warning('The API did not take the token and no new one settles it now, so the sign-in is kept and the call is answered as unavailable', ['method' => $method, 'path' => $path, 'renewal' => is_string($renewed) ? 'renewed' : $renewed->value]);

        return self::unavailable();
    }

    /**
     * Send a call of a quiet read, a part of a page reading itself again, which no person asked for
     * (SEC-21): marked so, with the token held as it is and never renewed. A read that can no longer read
     * (no token that can be sent, the API's `noCredential`, or its refusal for a second factor or a
     * reauthentication) notes the stop ({@see QuietReadStop}) and asks nothing more: no renewal, and so no
     * sign-in ended here.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  array<string, string>  $query  The query's fields.
     * @param  array<string, mixed>|string|null  $body  A JSON body, an opaque body, or null for none.
     * @param  array<string, string>  $headers  The operation's own headers.
     * @param  bool  $firstParty  Whether the operation is first-party only.
     *
     * @throws \RuntimeException When the API's address, the frontend's key or, for a first-party call,
     *                           the frontend's own addresses are not set.
     */
    private function sendQuietly(string $method, string $path, array $query, #[\SensitiveParameter] array|string|null $body, array $headers, bool $firstParty): Response
    {
        $token = $this->tokens->held();
        if (! is_string($token)) {
            QuietReadStop::note($this->request);
            $this->log->info('A part\'s own read has no token it may send, so it stops', ['method' => $method, 'path' => $path]);

            return self::unavailable();
        }
        $answer = $this->attempt($method, $path, $query, $body, $headers, $token, $firstParty, true);
        if (in_array(self::envelopeCode($answer), self::STOPS_A_QUIET_READ, true)) {
            QuietReadStop::note($this->request);
            $this->log->info('The API did not answer a part\'s own read as a read, so it stops', ['method' => $method, 'path' => $path, 'code' => self::envelopeCode($answer)]);
        }

        return $answer;
    }

    /**
     * Make one call within the request's deadline, and read what came back into an answer the client
     * can read.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  array<string, string>  $query  The query's fields.
     * @param  array<string, mixed>|string|null  $body  A JSON body, an opaque body, or null for none.
     * @param  array<string, string>  $headers  The operation's own headers.
     * @param  ?string  $token  The person's token, or null when nobody is signed in or the call is
     *                          key-only.
     * @param  bool  $firstParty  Whether the operation is first-party only.
     * @param  bool  $quiet  Whether the call is a quiet read's, marked as no person's.
     *
     * @throws \RuntimeException When the API's address, the frontend's key or, for a first-party call,
     *                           the frontend's own addresses are not set.
     */
    private function attempt(string $method, string $path, array $query, #[\SensitiveParameter] array|string|null $body, array $headers, #[\SensitiveParameter] ?string $token, bool $firstParty, bool $quiet = false): Response
    {
        $write = $method !== self::READ_METHOD;
        if ($write) {
            if (! $this->deadline->hasRoomFor($this->writeWait)) {
                $this->log->warning('The request has no time left for a write to the API to be answered, so it is not made', ['method' => $method, 'path' => $path]);

                return self::unavailable();
            }
            $wait = (float) $this->writeWait;
        } else {
            $wait = $this->deadline->waitFor(self::TIMEOUT);
            if ($wait === null) {
                $this->log->warning('The request has no time left for a call to the API, so it is not made', ['method' => $method, 'path' => $path]);

                return self::unavailable();
            }
        }
        $url = $this->wiring->apiUrl().$path.($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        $pending = $this->http->timeout($wait)
            ->withoutRedirecting()
            ->acceptJson()
            ->withHeaders([...$this->ownHeaders($token, $quiet), ...($firstParty ? $this->firstPartyHeaders() : []), ...$headers, ...$this->callerKeyHeaders()]);
        if (is_array($body)) {
            $pending = $pending->withBody((string) json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'application/json');
        } elseif (is_string($body)) {
            $pending = $pending->withBody($body, $headers['Content-Type'] ?? 'application/octet-stream');
        }

        try {
            $response = $pending->send($method, $url);
        } catch (ConnectionException $failure) {
            if ($write && ! self::neverSent($failure)) {
                $this->log->warning('A write to the API was sent and not answered, so whether it was done is not known', ['method' => $method, 'path' => $path, 'reason' => $failure->getMessage()]);

                return self::mayHaveGoneThrough();
            }
            $this->log->warning('The API could not be reached', ['method' => $method, 'path' => $path, 'reason' => $failure->getMessage()]);

            return self::unavailable();
        } catch (RequestException $failure) {
            return $this->notTheEnvelope($failure->response, $write, $method, $path);
        }
        if ($firstParty) {
            $this->keepHandle($response, $method, $path);
        }
        if ($response->successful()) {
            return $response;
        }
        if ($response->redirect()) {
            $this->log->warning('The API answered a redirect, which is not followed', ['method' => $method, 'path' => $path, 'status' => $response->status()]);

            return self::envelope(502, RefusalCode::Unexpected, 'The member system gave an answer this page cannot read. Try again in a minute.');
        }
        if (self::envelopeCode($response) === null) {
            return $this->notTheEnvelope($response, $write, $method, $path);
        }

        return $response;
    }

    /**
     * The answer for a failure that is not the API's envelope: a web server's error page, or an error
     * status whose body was cut off. A write answered with a server's error may have been done.
     *
     * @param  Response  $response  What came back, read by its status alone.
     * @param  bool  $write  Whether the call was a write.
     * @param  string  $method  The call's method, for the log.
     * @param  string  $path  The call's path, for the log.
     */
    private function notTheEnvelope(Response $response, bool $write, string $method, string $path): Response
    {
        $this->log->warning('The API answered a failure that is not its envelope', ['method' => $method, 'path' => $path, 'status' => $response->status()]);
        if ($write && $response->serverError()) {
            return self::mayHaveGoneThrough();
        }

        return self::envelope(502, RefusalCode::Unexpected, 'The member system gave an answer this page cannot read. Try again in a minute.');
    }

    /**
     * What of a call cannot be sent at all: a JSON body that is not UTF-8, or an operation's header
     * whose value a header cannot carry (a control character in an idempotency key a form sent).
     *
     * @param  array<string, mixed>|string|null  $body  The call's body.
     * @param  array<string, string>  $headers  The operation's own headers.
     * @return ?string The body or the header's name; null when all of it can be sent.
     */
    private static function unsendable(#[\SensitiveParameter] array|string|null $body, array $headers): ?string
    {
        if (is_array($body) && json_encode($body, JSON_UNESCAPED_SLASHES) === false) {
            return 'body';
        }
        foreach ($headers as $name => $value) {
            if (preg_match('/^[\x20\x09\x21-\x7E\x80-\xFF]*$/', $value) !== 1) {
                return $name;
            }
        }

        return null;
    }

    /**
     * The answer for a call that is not made now, or cannot be.
     */
    private static function unavailable(): Response
    {
        return self::envelope(503, RefusalCode::Unavailable, 'The member system could not be reached just now. Try again in a minute.');
    }

    /**
     * The answer for a write that was sent and not answered: it may have been done, so it is never
     * offered again as though it had not. A test scripts the same answer from here.
     */
    public static function mayHaveGoneThrough(): Response
    {
        return self::envelope(504, RefusalCode::Unexpected, 'The member system did not answer in time, so this may have gone through. Look at what it shows now before you send it again.');
    }

    /**
     * Whether a failed call failed before anything was sent: Guzzle says so with its connection failure
     * (the API's name not found, no connection made, or its security refused, in time or not). Any other
     * failure, a timeout after the connection was made among them, may have come after the API acted.
     *
     * @param  ConnectionException  $failure  The failure.
     */
    private static function neverSent(ConnectionException $failure): bool
    {
        return $failure->getPrevious() instanceof ConnectException;
    }

    /**
     * The headers a first-party call carries beside those of every call: the browser's handle where it
     * has one, what the browser says it is where it says, and the frontend's own address it used.
     *
     * @return array<string, string>
     *
     * @throws \RuntimeException When MH_FRONTEND_ADDRESSES is not set or holds what is not an address.
     */
    private function firstPartyHeaders(): array
    {
        $headers = [self::ORIGIN_HEADER => $this->wiring->addressToState($this->request->getSchemeAndHttpHost())];
        $handle = $this->handle->current();
        if ($handle !== null) {
            $headers[self::BROWSER_HEADER] = $handle;
        }
        $device = $this->request->userAgent();
        if (is_string($device) && $device !== '') {
            $headers[self::DEVICE_HEADER] = mb_substr($device, 0, self::DEVICE_MOST, 'UTF-8');
        }

        return $headers;
    }

    /**
     * Keep the handle a first-party call's answer gives, where it gives one.
     *
     * @param  Response  $response  The API's answer.
     * @param  string  $method  The call's method, for the log.
     * @param  string  $path  The call's path, for the log.
     */
    private function keepHandle(Response $response, string $method, string $path): void
    {
        $given = $response->header(self::BROWSER_HEADER);
        if ($given !== '' && ! $this->handle->replace($given)) {
            $this->log->warning('The API answered a browser handle that is not of the shape it gives, so it is not kept', ['method' => $method, 'path' => $path]);
        }
    }

    /**
     * The headers every call carries.
     *
     * @param  ?string  $token  The person's token, or null when nobody is signed in.
     * @param  bool  $quiet  Whether the call is a quiet read's, which is marked as no person's.
     * @return array<string, string>
     */
    private function ownHeaders(#[\SensitiveParameter] ?string $token, bool $quiet): array
    {
        $headers = [self::KEY_HEADER => $this->wiring->frontendKey()];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }
        if ($quiet) {
            $headers[self::READ_AGAIN_HEADER] = '1';
        }
        $facts = $this->addresses->of($this->request);
        $stated = $facts instanceof AddressFacts ? $facts->addressToState() : null;
        if ($stated !== null) {
            $headers[self::ADDRESS_HEADER] = $stated;
        }
        $requestId = $this->context->get(TraceRequest::CONTEXT_KEY);
        if (is_string($requestId)) {
            $headers[TraceRequest::HEADER] = $requestId;
        }

        return $headers;
    }

    /**
     * The header of a call that carries a key for the browser: that key, last, so that nothing an
     * operation names can stand in its place; none for any other call.
     *
     * @return array<string, string>
     */
    private function callerKeyHeaders(): array
    {
        return $this->callerKey === null ? [] : [self::CALLER_KEY_HEADER => $this->callerKey];
    }

    /**
     * The refusal code of an answer that is the API's envelope.
     *
     * @param  Response  $response  An answer.
     * @return ?string Null when the answer is a success or is not the envelope.
     */
    private static function envelopeCode(Response $response): ?string
    {
        if ($response->successful()) {
            return null;
        }
        $answer = json_decode($response->body(), true);
        if (! is_array($answer) || ! is_array($answer['error'] ?? null)) {
            return null;
        }
        $error = $answer['error'];
        foreach (['code', 'message', 'devMessage'] as $field) {
            if (! is_string($error[$field] ?? null)) {
                return null;
            }
        }
        if (! is_array($error['fields'] ?? null)) {
            return null;
        }

        return (string) $error['code'];
    }

    /**
     * An answer in the API's envelope, for a failure the API did not answer itself.
     *
     * @param  int  $status  The status it stands for.
     * @param  RefusalCode  $code  The refusal's code.
     * @param  string  $message  The sentence for the person.
     */
    private static function envelope(int $status, RefusalCode $code, string $message): Response
    {
        $body = (string) json_encode(['error' => [
            'code' => $code->value,
            'message' => $message,
            'devMessage' => 'The frontend made this answer: the API did not give one it could read. The frontend\'s log has the reason.',
            'fields' => new \stdClass,
        ]], JSON_THROW_ON_ERROR);

        return new Response(new PsrResponse($status, ['Content-Type' => 'application/json'], $body));
    }
}
