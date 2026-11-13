<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\ApiClient\ApiTransport;
use App\ApiClient\RefusalCode;
use App\Contracts\AccessTokens;
use App\Http\Middleware\TraceRequest;
use App\Support\Api\AddressFacts;
use App\Support\FrontendWiring;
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
 * the log. An answer of `noCredential` to a call made with a
 * token means the sign-in session ended on the server's side, so it ends here too (SEC-21).
 */
final readonly class HttpApiTransport implements ApiTransport
{
    /** How long a call may take, in seconds. */
    public const int TIMEOUT = 15;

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
     */
    public function __construct(
        private Factory $http,
        private FrontendWiring $wiring,
        private AccessTokens $tokens,
        private CallerAddress $addresses,
        private Request $request,
        private Repository $context,
        private LoggerInterface $log,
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
        $url = $this->wiring->apiUrl().$path.($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        $token = $this->tokens->current();
        $pending = $this->http->timeout(self::TIMEOUT)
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
            $this->log->warning('The API could not be reached', ['method' => $method, 'path' => $path, 'reason' => $failure->getMessage()]);

            return self::envelope(503, RefusalCode::Unavailable, 'The member system could not be reached just now. Try again in a minute.');
        }
        if ($response->successful()) {
            return $response;
        }
        if ($response->redirect()) {
            $this->log->warning('The API answered a redirect, which is not followed', ['method' => $method, 'path' => $path, 'status' => $response->status()]);

            return self::envelope(502, RefusalCode::Unexpected, 'The member system gave an answer this page cannot read. Try again in a minute.');
        }
        $code = self::envelopeCode($response);
        if ($code === null) {
            $this->log->warning('The API answered a failure that is not its envelope', ['method' => $method, 'path' => $path, 'status' => $response->status()]);

            return self::envelope(502, RefusalCode::Unexpected, 'The member system gave an answer this page cannot read. Try again in a minute.');
        }
        if ($token !== null && $code === RefusalCode::NoCredential->value) {
            $this->tokens->refused();
        }

        return $response;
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
     * @param  Response  $response  A failed answer.
     * @return ?string Null when the answer is not the envelope.
     */
    private static function envelopeCode(Response $response): ?string
    {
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
