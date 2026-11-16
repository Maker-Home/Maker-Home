<?php

declare(strict_types=1);

namespace Plugins\Square;

use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * Square's API, as the vendor documents it, and only the endpoints this plugin uses: each is under
 * `https://connect.squareup.com/v2/`, or `https://connect.squareupsandbox.com/v2/` for the sandbox,
 * called with the seller's access token as a bearer token, a body as JSON and a read's arguments in the
 * query. Every call names the API version Square's SDK names ({@see SquareSdk::apiVersion()}), in the
 * `Square-Version` header, so what Square answers is read as that version gives it and never as the
 * developer console happens to be set; the version Square answers under is handed back with the answer.
 * It serves the reads of {@see SquareReading} alone, until they too go through the SDK. Only those two fixed addresses are called, never one
 * from a setting.
 *
 * Every call verifies the certificate, follows no redirect, takes HTTPS alone, and gives up past a time
 * limit and a size limit. A call that cannot reach Square in time is a time-out fault, and one cut off
 * past the size limit a failure. An answer of 2xx or 4xx with a JSON body is handed back to be read, since
 * Square says in a 4xx why it refused. An answer over the rate limit is a refusal with code `unavailable`,
 * since Square turned the request away before doing it. Any other answer (of 5xx, not JSON, or larger
 * than the plugin takes) is a refusal with code `unavailable` for a read, which does nothing; for a call
 * that acts it is a failure that is thrown, since Square may have acted, and a refusal would say it did
 * not. Neither carries anything of the body. A token is never in a refusal, a fault or the log.
 */
final readonly class SquareApi
{
    /** The API's address. */
    public const string ADDRESS = 'https://connect.squareup.com/v2/';

    /** The sandbox's address. */
    public const string SANDBOX_ADDRESS = 'https://connect.squareupsandbox.com/v2/';

    /** The most seconds one request may take, inside the registry's limit on one plugin call. */
    public const int TIMEOUT_SECONDS = 10;

    /** The largest answer taken. */
    public const int MAXIMUM_BYTES = 2_000_000;

    /** The header a request names its API version in, and an answer the version it was made under. */
    public const string VERSION_HEADER = 'Square-Version';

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
     * @param  SquareSettings  $settings  The settings, which can call: the token and the sandbox.
     * @return SquareAnswer|Refusal The answer to read; a refusal with code `unavailable`.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    public function get(string $path, array $query, SquareSettings $settings): SquareAnswer|Refusal
    {
        return $this->answerOf($this->send($path, $settings, static fn (PendingRequest $http, string $address): Response => $http->get($address, $query)), $path, false);
    }

    /**
     * Write: a POST with its body as JSON.
     *
     * @param  string  $path  The endpoint's path under /v2/.
     * @param  array<string, mixed>  $body  Its body.
     * @param  SquareSettings  $settings  The settings, which can call: the token and the sandbox.
     * @param  bool  $acts  Whether the call acts at Square; false for the few reads Square takes as a POST.
     * @return SquareAnswer|Refusal The answer to read; a refusal with code `unavailable`, which for a call
     *                              that acts means Square turned it away undone.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit, or, for a call that acts, is
     *                       one that cannot tell whether Square acted.
     * @throws PluginNonsense When, for a call that acts, its answer is not JSON.
     */
    public function post(string $path, array $body, SquareSettings $settings, bool $acts = true): SquareAnswer|Refusal
    {
        return $this->answerOf($this->send($path, $settings, static fn (PendingRequest $http, string $address): Response => $http->asJson()->post($address, $body === [] ? new \stdClass : $body)), $path, $acts);
    }

    /**
     * Remove: a DELETE, which acts.
     *
     * @param  string  $path  The endpoint's path under /v2/, such as customers and an id.
     * @param  SquareSettings  $settings  The settings, which can call: the token and the sandbox.
     * @return SquareAnswer|Refusal The answer to read; a refusal with code `unavailable`, which means Square
     *                              turned it away undone.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit, or cannot tell whether Square acted.
     * @throws PluginNonsense When its answer is not JSON.
     */
    public function delete(string $path, SquareSettings $settings): SquareAnswer|Refusal
    {
        return $this->answerOf($this->send($path, $settings, static fn (PendingRequest $http, string $address): Response => $http->delete($address)), $path, true);
    }

    /**
     * Make one request, with the care every call out takes, under the settings' token and the SDK's version.
     *
     * @param  string  $path  The endpoint's path.
     * @param  SquareSettings  $settings  The settings, which can call.
     * @param  \Closure(PendingRequest, string): Response  $request  Makes the request.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     * @throws \LogicException When the path is not one, or the settings cannot call.
     */
    private function send(string $path, SquareSettings $settings, \Closure $request): Response
    {
        if (preg_match(self::PATH, $path) !== 1) {
            throw new \LogicException('A path of Square\'s API is segments such as payments or cards/<id>/disable.');
        }
        if ($settings->callRefusal() !== null) {
            throw new \LogicException('Square is called only with settings that can call.');
        }
        $tooLarge = new \ArrayObject;
        try {
            $http = $this->http->withOptions($this->options($tooLarge))->withToken((string) $settings->accessToken)->withHeaders([self::VERSION_HEADER => SquareSdk::apiVersion()])->acceptJson();

            return $request($http, ($settings->sandbox ? self::SANDBOX_ADDRESS : self::ADDRESS).$path);
        } catch (HttpClientException|GuzzleException) {
            // The library hands back every failed transfer, the size guard's among them, as its own exception.
            throw count($tooLarge) > 0 ? new PluginFailure('Square\'s answer was larger than the plugin takes.') : new PluginTimedOut('Square could not be reached in time.');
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

                throw new \RuntimeException('Square\'s answer was larger than the plugin takes.');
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
     * @throws PluginFailure When a call that acts is answered with what cannot tell whether Square acted.
     * @throws PluginNonsense When a call that acts is answered with what is not JSON.
     */
    private function answerOf(Response $response, string $path, bool $acts): SquareAnswer|Refusal
    {
        $endpoint = strtok($path, '/');
        $status = $response->status();
        if ($status === 429) {
            return self::refused("Square's {$endpoint} is over its rate limit.");
        }
        if ($status >= 500 || $status < 200 || ($status >= 300 && $status < 400)) {
            return $acts ? throw new PluginFailure("Square answered {$endpoint} with status {$status}, which does not say whether it acted.") : self::refused("Square answered {$endpoint} with status {$status}.");
        }
        $body = $response->body();
        if (strlen($body) > self::MAXIMUM_BYTES) {
            return $acts ? throw new PluginFailure('Square\'s answer was larger than the plugin takes.') : self::refused("Square's answer to {$endpoint} was larger than the plugin takes.");
        }
        try {
            $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $decoded = null;
        }
        if (! is_array($decoded)) {
            return $acts ? throw new PluginNonsense("Square's answer to {$endpoint} is not JSON of the form its documentation gives.") : self::refused("Square's answer to {$endpoint} is not what its documentation gives.");
        }

        $version = $response->header(self::VERSION_HEADER);

        return new SquareAnswer($status, $decoded, $version === '' ? null : mb_substr($version, 0, 40));
    }

    /**
     * A refusal of Square's.
     *
     * @param  string  $why  What happened, for an admin; nothing of the answer's body.
     */
    private static function refused(string $why): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $why, 'The payment plugin\'s outside system did not answer as its documentation gives.');
    }
}
