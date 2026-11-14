<?php

declare(strict_types=1);

namespace Providers\Square;

use App\Contracts\Capabilities\ProviderFailure;
use App\Contracts\Capabilities\ProviderNonsense;
use App\Contracts\Capabilities\ProviderTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * Square's API, as the vendor documents it, and only the endpoints this provider uses: each is under
 * `https://connect.squareup.com/v2/`, or `https://connect.squareupsandbox.com/v2/` for the sandbox,
 * called with the seller's access token as a bearer token, a body as JSON and a read's arguments in the
 * query. No `Square-Version` header is sent, so the API version is the one the application is set to in
 * Square's developer console. Only those two fixed addresses are called, never one from a setting.
 *
 * Every call verifies the certificate, follows no redirect, takes HTTPS alone, and gives up past a time
 * limit and a size limit. A call that cannot reach Square in time is a time-out fault, and one cut off
 * past the size limit a failure. An answer of 2xx or 4xx with a JSON body is handed back to be read, since
 * Square says in a 4xx why it refused. An answer over the rate limit is a refusal with code `unavailable`,
 * since Square turned the request away before doing it. Any other answer (of 5xx, not JSON, or larger
 * than the provider takes) is a refusal with code `unavailable` for a read, which does nothing; for a call
 * that acts it is a failure that is thrown, since Square may have acted, and a refusal would say it did
 * not. Neither carries anything of the body. A token is never in a refusal, a fault or the log.
 */
final readonly class SquareApi
{
    /** The API's address. */
    public const string ADDRESS = 'https://connect.squareup.com/v2/';

    /** The sandbox's address. */
    public const string SANDBOX_ADDRESS = 'https://connect.squareupsandbox.com/v2/';

    /** The most seconds one request may take, inside the registry's limit on one provider call. */
    public const int TIMEOUT_SECONDS = 10;

    /** The largest answer taken. */
    public const int MAXIMUM_BYTES = 2_000_000;

    /** What a path looks like: segments of letters, digits and the few marks Square's ids carry. */
    private const string PATH = '/^[a-z][a-z-]*(\/[A-Za-z0-9:_%-]+)*$/';

    /**
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  ?string  $authorities  The file of the authorities a certificate is verified against; null
     *                                for the system's own. A certificate is verified either way.
     */
    public function __construct(
        private Factory $http,
        private ?string $authorities = null,
    ) {}

    /**
     * A path of segments, each escaped for the address.
     *
     * @param  string  ...$segments  The segments, such as cards, an id and disable.
     */
    public static function path(string ...$segments): string
    {
        return implode('/', array_map(static fn (string $segment): string => rawurlencode($segment), $segments));
    }

    /**
     * Read: a GET with its arguments in the query.
     *
     * @param  string  $path  The endpoint's path under /v2/.
     * @param  array<string, string|int>  $query  Its arguments.
     * @param  string  $token  The access token.
     * @param  bool  $sandbox  Whether it goes to the sandbox.
     * @return SquareAnswer|Refusal The answer to read; a refusal with code `unavailable`.
     *
     * @throws ProviderTimedOut When Square cannot be reached in time.
     * @throws ProviderFailure When its answer is cut off past the size limit.
     */
    public function get(string $path, array $query, #[\SensitiveParameter] string $token, bool $sandbox): SquareAnswer|Refusal
    {
        return $this->answerOf($this->send($path, $sandbox, static fn (Factory $http, string $address, array $options): Response => $http->withOptions($options)->withToken($token)->acceptJson()->get($address, $query)), $path, false);
    }

    /**
     * Write: a POST with its body as JSON.
     *
     * @param  string  $path  The endpoint's path under /v2/.
     * @param  array<string, mixed>  $body  Its body.
     * @param  string  $token  The access token.
     * @param  bool  $sandbox  Whether it goes to the sandbox.
     * @param  bool  $acts  Whether the call acts at Square; false for the few reads Square takes as a POST.
     * @return SquareAnswer|Refusal The answer to read; a refusal with code `unavailable`, which for a call
     *                              that acts means Square turned it away undone.
     *
     * @throws ProviderTimedOut When Square cannot be reached in time.
     * @throws ProviderFailure When its answer is cut off past the size limit, or, for a call that acts, is
     *                         one that cannot tell whether Square acted.
     * @throws ProviderNonsense When, for a call that acts, its answer is not JSON.
     */
    public function post(string $path, array $body, #[\SensitiveParameter] string $token, bool $sandbox, bool $acts = true): SquareAnswer|Refusal
    {
        return $this->answerOf($this->send($path, $sandbox, static fn (Factory $http, string $address, array $options): Response => $http->withOptions($options)->withToken($token)->acceptJson()->asJson()->post($address, $body === [] ? new \stdClass : $body)), $path, $acts);
    }

    /**
     * Make one request, with the care every call out takes.
     *
     * @param  string  $path  The endpoint's path.
     * @param  bool  $sandbox  Whether it goes to the sandbox.
     * @param  \Closure(Factory, string, array<string, mixed>): Response  $request  Makes the request.
     *
     * @throws ProviderTimedOut When Square cannot be reached in time.
     * @throws ProviderFailure When its answer is cut off past the size limit.
     * @throws \LogicException When the path is not one.
     */
    private function send(string $path, bool $sandbox, \Closure $request): Response
    {
        if (preg_match(self::PATH, $path) !== 1) {
            throw new \LogicException('A path of Square\'s API is segments such as payments or cards/<id>/disable.');
        }
        $tooLarge = new \ArrayObject;
        try {
            return $request($this->http, ($sandbox ? self::SANDBOX_ADDRESS : self::ADDRESS).$path, $this->options($tooLarge));
        } catch (HttpClientException|GuzzleException) {
            // The library hands back every failed transfer, the size guard's among them, as its own exception.
            throw count($tooLarge) > 0 ? new ProviderFailure('Square\'s answer was larger than the provider takes.') : new ProviderTimedOut('Square could not be reached in time.');
        }
    }

    /**
     * The client's options: the certificate verified, no redirect, HTTPS only, and the two limits.
     *
     * @param  \ArrayObject<int, true>  $tooLarge  Gains an entry when the answer passes the size limit.
     * @return array<string, mixed>
     */
    private function options(\ArrayObject $tooLarge): array
    {
        $guard = static function (int|float $expected, int|float $received) use ($tooLarge): void {
            if ($expected > self::MAXIMUM_BYTES || $received > self::MAXIMUM_BYTES) {
                $tooLarge->append(true);

                throw new \RuntimeException('Square\'s answer was larger than the provider takes.');
            }
        };

        return [
            'verify' => $this->authorities ?? true,
            'allow_redirects' => false,
            'protocols' => ['https'],
            'timeout' => self::TIMEOUT_SECONDS,
            'connect_timeout' => self::TIMEOUT_SECONDS,
            'http_errors' => false,
            'on_headers' => static function (ResponseInterface $response) use ($guard): void {
                $length = $response->getHeaderLine('Content-Length');
                $guard(is_numeric($length) ? (int) $length : 0, 0);
            },
            'progress' => static function (int|float $downloadTotal, int|float $downloaded) use ($guard): void {
                $guard($downloadTotal, $downloaded);
            },
        ];
    }

    /**
     * The answer to read, when it is a whole answer of JSON within the size limit and not a failure of
     * Square's own. Over the rate limit Square did nothing, so that is a refusal for any call; any other
     * answer that cannot be read is a refusal for a read and is thrown for a call that acts.
     *
     * @param  Response  $response  The answer.
     * @param  string  $path  The endpoint, for the message.
     * @param  bool  $acts  Whether the call acts at Square.
     *
     * @throws ProviderFailure When a call that acts is answered with what cannot tell whether Square acted.
     * @throws ProviderNonsense When a call that acts is answered with what is not JSON.
     */
    private function answerOf(Response $response, string $path, bool $acts): SquareAnswer|Refusal
    {
        $endpoint = strtok($path, '/');
        $status = $response->status();
        if ($status === 429) {
            return self::refused("Square's {$endpoint} is over its rate limit.");
        }
        if ($status >= 500 || $status < 200 || ($status >= 300 && $status < 400)) {
            return $acts ? throw new ProviderFailure("Square answered {$endpoint} with status {$status}, which does not say whether it acted.") : self::refused("Square answered {$endpoint} with status {$status}.");
        }
        $body = $response->body();
        if (strlen($body) > self::MAXIMUM_BYTES) {
            return $acts ? throw new ProviderFailure('Square\'s answer was larger than the provider takes.') : self::refused("Square's answer to {$endpoint} was larger than the provider takes.");
        }
        try {
            $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $decoded = null;
        }
        if (! is_array($decoded)) {
            return $acts ? throw new ProviderNonsense("Square's answer to {$endpoint} is not JSON of the form its documentation gives.") : self::refused("Square's answer to {$endpoint} is not what its documentation gives.");
        }

        return new SquareAnswer($status, $decoded);
    }

    /**
     * A refusal of Square's.
     *
     * @param  string  $why  What happened, for an admin; nothing of the answer's body.
     */
    private static function refused(string $why): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $why, 'The payment provider\'s outside system did not answer as its documentation gives.');
    }
}
