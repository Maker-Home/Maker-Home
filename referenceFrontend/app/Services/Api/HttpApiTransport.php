<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\ApiClient\ApiTransport;
use App\ApiClient\RefusalCode;
use App\Contracts\AccessTokens;
use App\Enums\SignInRefusal;
use App\Http\Middleware\TraceRequest;
use App\Support\Api\AddressFacts;
use App\Support\FrontendWiring;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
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
 * the log.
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
    ) {}

    /**
     * Send one call and give back its answer, whatever its status.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  array<string, string>  $query  The query's fields.
     * @param  array<string, mixed>|string|null  $body  A JSON body as its fields, an opaque body as its bytes, or null for none.
     * @param  array<string, string>  $headers  The headers the operation takes, such as Idempotency-Key.
     *
     * @throws \RuntimeException When the frontend's address or key is not set.
     */
    #[\Override]
    public function send(string $method, string $path, array $query, array|string|null $body, array $headers): Response
    {
        $token = $this->tokens->current();
        if ($token === SignInRefusal::Refused) {
            $this->log->info('The sign-in ended earlier in this request, so the call is not made as nobody', ['method' => $method, 'path' => $path]);

            return self::envelope(401, RefusalCode::NoCredential, SignInRefusal::Refused->message());
        }
        if ($token instanceof SignInRefusal) {
            $this->log->warning('No token can be sent for the person signed in until it is renewed, so the call is not made', ['method' => $method, 'path' => $path]);

            return self::unavailable();
        }
        $answer = $this->attempt($method, $path, $query, $body, $headers, $token);
        if ($token === null || self::envelopeCode($answer) !== RefusalCode::NoCredential->value) {
            return $answer;
        }
        $renewed = $this->tokens->notTaken();
        if ($renewed === SignInRefusal::Refused) {
            return $answer;
        }
        if (is_string($renewed)) {
            $again = $this->attempt($method, $path, $query, $body, $headers, $renewed);
            if (self::envelopeCode($again) !== RefusalCode::NoCredential->value) {
                return $again;
            }
        }
        $this->log->warning('The API did not take the token and no new one settles it now, so the sign-in is kept and the call is answered as unavailable', ['method' => $method, 'path' => $path, 'renewal' => is_string($renewed) ? 'renewed' : $renewed->value]);

        return self::unavailable();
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
     * @param  ?string  $token  The person's token, or null when nobody is signed in.
     *
     * @throws \RuntimeException When the frontend's address or key is not set.
     */
    private function attempt(string $method, string $path, array $query, array|string|null $body, array $headers, ?string $token): Response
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
            ->withHeaders([...$this->ownHeaders($token), ...$headers]);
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
        }
        if ($response->successful()) {
            return $response;
        }
        if ($response->redirect()) {
            $this->log->warning('The API answered a redirect, which is not followed', ['method' => $method, 'path' => $path, 'status' => $response->status()]);

            return self::envelope(502, RefusalCode::Unexpected, 'The member system gave an answer this page cannot read. Try again in a minute.');
        }
        if (self::envelopeCode($response) === null) {
            $this->log->warning('The API answered a failure that is not its envelope', ['method' => $method, 'path' => $path, 'status' => $response->status()]);
            if ($write && $response->serverError()) {
                return self::mayHaveGoneThrough();
            }

            return self::envelope(502, RefusalCode::Unexpected, 'The member system gave an answer this page cannot read. Try again in a minute.');
        }

        return $response;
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
     * offered again as though it had not.
     */
    private static function mayHaveGoneThrough(): Response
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
     * The headers every call carries.
     *
     * @param  ?string  $token  The person's token, or null when nobody is signed in.
     * @return array<string, string>
     */
    private function ownHeaders(?string $token): array
    {
        $headers = [self::KEY_HEADER => $this->wiring->frontendKey()];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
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
