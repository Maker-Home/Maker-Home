<?php

declare(strict_types=1);

namespace Plugins\Square;

use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Composer\InstalledVersions;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\TooManyRedirectsException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Square\Core\Client\RetryDecoratingClient;
use Square\Core\Pagination\Page;
use Square\Core\Pagination\Pager;
use Square\Environments;
use Square\Exceptions\SquareApiException;
use Square\Exceptions\SquareException;
use Square\SquareClient;

/**
 * Square's official PHP SDK (`square/square`), made from the plugin's settings (docs/design.md D291):
 * the access token, the address of production or of the sandbox as the `sandbox` setting says, and
 * Laravel's HTTP client. The SDK builds every request, names the API version it was written to in the
 * `Square-Version` header, reads every answer into its own types and retries. The lock file fixes the
 * SDK, and so the version.
 *
 * The SDK is handed this class as its HTTP client, which sends each request through Laravel's client
 * with the care every call out takes: the certificate verified, no redirect followed, HTTPS alone, and a
 * timeout and a size limit. A redirect, an answer cut off past the size limit and a request that cannot
 * reach Square in time are each the SDK's transfer exception, which it retries. The SDK retries a
 * request once, on a timeout, on Square's own failure (5xx) and over the rate limit (429), with the same
 * body and so the same idempotency key; it waits no more than {@see MAX_RETRY_WAIT_MICROSECONDS} between
 * the two tries, so both tries end inside the core's limit on one plugin call.
 *
 * {@see call()} turns what the SDK throws into the plugin's own answers, with nothing of the body in
 * them: a timeout is a timeout fault, and an answer cut off past the size limit a failure. An answer of
 * 4xx with a JSON body is handed back, as the SDK's exception, to be read, since Square says in a 4xx
 * why it refused. Over the rate limit Square did nothing, so that is a refusal with code `unavailable`
 * for any call. Any other answer (a redirect, 5xx, or one that is not JSON of the form the SDK reads) is
 * a refusal with code `unavailable` for a read, which does nothing; for a call that acts it is a failure
 * or a nonsense fault that is thrown, since Square may have acted, and a refusal would say it did not. A
 * token is never in a refusal, a fault or the log.
 */
final readonly class SquareSdk implements ClientInterface
{
    /** The most seconds one try may take, inside the core's limit on one plugin call. */
    public const int TIMEOUT_SECONDS = 10;

    /** The largest answer taken. */
    public const int MAXIMUM_BYTES = 2_000_000;

    /** How many times the SDK retries a request. */
    public const int RETRIES = 1;

    /** The longest wait between two tries, in microseconds, whatever Square's `Retry-After` asks. */
    public const int MAX_RETRY_WAIT_MICROSECONDS = 2_000_000;

    /** The wait the SDK's backoff starts from, in milliseconds, as the SDK's own default. */
    private const int RETRY_BASE_MILLISECONDS = 1_000;

    /** The SDK's package, whose version ends with the API version it names. */
    private const string PACKAGE = 'square/square';

    /** Waits between two tries, given the microseconds the SDK asks for. */
    private \Closure $sleep;

    /**
     * The wait is taken as a callable, a value with a default, so that the registry reads it as nothing
     * the container gives.
     *
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  ?string  $authorities  The file of the authorities a certificate is verified against; null
     *                                for the system's own. A certificate is verified either way.
     * @param  ?callable(int): void  $sleep  Waits between two tries, given the microseconds; a test gives
     *                                       one that does not wait. Null waits for real.
     */
    public function __construct(
        private Factory $http,
        private ?string $authorities = null,
        ?callable $sleep = null,
    ) {
        $this->sleep = $sleep === null ? static function (int $microseconds): void {
            usleep($microseconds);
        } : \Closure::fromCallable($sleep);
    }

    /**
     * The API version the SDK names in every request: the last part of its own version, as Square
     * numbers its releases, written as Square writes a version.
     *
     * @throws \LogicException When the SDK installed is not numbered so.
     */
    public static function apiVersion(): string
    {
        $version = (string) InstalledVersions::getVersion(self::PACKAGE);
        if (preg_match('/\.(\d{4})(\d{2})(\d{2})$/', $version, $parts) !== 1) {
            throw new \LogicException('The Square SDK installed does not end its version with the API version it names.');
        }

        return "{$parts[1]}-{$parts[2]}-{$parts[3]}";
    }

    /**
     * The SDK's client, under the settings' token and at the address the sandbox setting chooses.
     *
     * @param  SquareSettings  $settings  The settings, which can call.
     *
     * @throws \LogicException When the settings cannot call.
     */
    public function client(SquareSettings $settings): SquareClient
    {
        if ($settings->callRefusal() !== null) {
            throw new \LogicException('Square is called only with settings that can call.');
        }
        $sleep = $this->sleep;
        $retrying = new RetryDecoratingClient($this, self::RETRIES, self::RETRY_BASE_MILLISECONDS, static function (int $microseconds) use ($sleep): void {
            $sleep(min(max(0, $microseconds), self::MAX_RETRY_WAIT_MICROSECONDS));
        });

        return new SquareClient((string) $settings->accessToken, null, [
            'baseUrl' => ($settings->sandbox ? Environments::Sandbox : Environments::Production)->value,
            'client' => $retrying,
            // The retries are the client above, whose wait is bounded; the SDK's own outer one tries once.
            'maxRetries' => 0,
        ]);
    }

    /**
     * Make one call through the SDK, and turn what it throws into the plugin's own answers.
     *
     * @template TAnswer
     *
     * @param  SquareSettings  $settings  The settings, which can call.
     * @param  string  $endpoint  The endpoint, such as payments, for a message.
     * @param  bool  $acts  Whether the call acts at Square; false for a read, and for the few reads Square
     *                      takes as a POST.
     * @param  \Closure(SquareClient): TAnswer  $call  Makes the call.
     * @return TAnswer|SquareApiException|Refusal The SDK's typed answer; its exception for an answer of
     *                                            4xx with a JSON body, to be read; a refusal with code
     *                                            `unavailable`, which for a call that acts means Square
     *                                            turned it away undone.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit, or, for a call that acts, is
     *                       one that cannot tell whether Square acted.
     * @throws PluginNonsense When, for a call that acts, its answer is not of the form the SDK reads.
     * @throws \LogicException When the settings cannot call.
     */
    public function call(SquareSettings $settings, string $endpoint, bool $acts, \Closure $call): mixed
    {
        $client = $this->client($settings);
        try {
            return $call($client);
        } catch (SquareApiException $refused) {
            return $this->refusedAnswer($refused, $endpoint, $acts);
        } catch (SquareException $failed) {
            $cause = $failed->getPrevious();

            return match (true) {
                $cause instanceof ConnectException => throw new PluginTimedOut('Square could not be reached in time.'),
                $cause instanceof TooManyRedirectsException => $acts ? throw new PluginFailure("Square answered {$endpoint} with a redirect, which does not say whether it acted.") : self::refused("Square answered {$endpoint} with a redirect."),
                $cause instanceof TransferException => throw new PluginFailure('Square\'s answer was larger than the plugin takes.'),
                default => $acts ? throw new PluginNonsense("Square's answer to {$endpoint} is not JSON of the form its documentation gives.") : self::refused("Square's answer to {$endpoint} is not what its documentation gives."),
            };
        } catch (\TypeError $mistyped) {
            // The SDK reads an answer into its types by their constructors, so a field of another type than
            // Square documents is a type error thrown in the SDK's own code; one thrown elsewhere is not this.
            if (! self::thrownBySdk($mistyped)) {
                throw $mistyped;
            }

            return $acts ? throw new PluginNonsense("Square's answer to {$endpoint} is not JSON of the form its documentation gives.") : self::refused("Square's answer to {$endpoint} is not what its documentation gives.");
        }
    }

    /**
     * One page of a list, with Square's cursor of the next, read by the SDK's own call for one page: the
     * private method its pager calls for each page (`_list`, `_listEntries`), which takes the SDK's request
     * type and answers its typed list, cursor and all. The pager the SDK makes public keeps Square's cursor
     * to itself, and a page the plugin hands the core carries that cursor, so the core can ask for the
     * next page in a later call. Called inside {@see call()}, whose translation of what it throws stands.
     *
     * @param  object  $group  The SDK's client of one API, such as the payouts'.
     * @param  string  $method  The SDK's own method that reads one page.
     * @param  object  $request  The SDK's request type for the list, its cursor set where a page is not the first.
     * @return mixed The SDK's typed list answer.
     *
     * @throws \ReflectionException When the SDK installed has no such method, which its tests show at once.
     */
    public function onePage(object $group, string $method, object $request): mixed
    {
        return (new \ReflectionMethod($group, $method))->invoke($group, $request);
    }

    /**
     * Read a list the SDK reads page by page, one page at a time, each fetched only when it is asked for.
     * It yields each page, and stops after yielding a refusal or the SDK's exception for an answer to be
     * read; the faults of {@see call()} are thrown.
     *
     * @param  SquareSettings  $settings  The settings, which can call.
     * @param  string  $endpoint  The endpoint, such as payments, for a message.
     * @param  \Closure(SquareClient): Pager<mixed>  $list  Makes the SDK's pager.
     * @return \Generator<int, Page<mixed>|SquareApiException|Refusal, mixed, void>
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit.
     */
    public function pages(SquareSettings $settings, string $endpoint, \Closure $list): \Generator
    {
        $pages = null;
        while (true) {
            $page = $this->call($settings, $endpoint, false, static function (SquareClient $client) use (&$pages, $list): ?Page {
                if ($pages === null) {
                    $pages = $list($client)->getPages();
                } else {
                    $pages->next();
                }

                return $pages->valid() ? $pages->current() : null;
            });
            if ($page === null) {
                return;
            }
            yield $page;
            if (! $page instanceof Page) {
                return;
            }
        }
    }

    /**
     * Send one request the SDK built, through Laravel's client, with the care every call out takes. A
     * redirect, an answer past the size limit and a request that cannot reach Square in time are each
     * thrown as a transfer exception, which the SDK retries and then hands back as its own.
     *
     * @param  RequestInterface  $request  The request.
     *
     * @throws ConnectException When Square cannot be reached in time.
     * @throws TooManyRedirectsException When Square answers with a redirect, which is not followed.
     * @throws TransferException When the answer is larger than the plugin takes.
     */
    #[\Override]
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $tooLarge = new \ArrayObject;
        $headers = [];
        foreach (array_keys($request->getHeaders()) as $name) {
            if (! in_array(strtolower((string) $name), ['host', 'content-type', 'content-length'], true)) {
                $headers[(string) $name] = $request->getHeaderLine((string) $name);
            }
        }
        $body = (string) $request->getBody();
        try {
            $http = $this->http->withOptions($this->options($tooLarge))->withHeaders($headers);
            if ($body !== '') {
                $http = $http->withBody($body, $request->getHeaderLine('Content-Type') === '' ? 'application/json' : $request->getHeaderLine('Content-Type'));
            }
            $response = $http->send($request->getMethod(), (string) $request->getUri());
        } catch (HttpClientException|GuzzleException) {
            // Laravel's client hands back every failed transfer, the size guard's among them, as its own exception.
            throw count($tooLarge) > 0 ? new TransferException('Square\'s answer was larger than the plugin takes.', $request) : new ConnectException('Square could not be reached in time.', $request);
        }
        $answer = $response->body();
        if (strlen($answer) > self::MAXIMUM_BYTES) {
            throw new TransferException('Square\'s answer was larger than the plugin takes.', $request);
        }
        $status = $response->status();
        $psr = new PsrResponse($status, $response->headers(), $answer);
        if ($status >= 300 && $status < 400) {
            throw new TooManyRedirectsException('Square answered with a redirect, which is not followed.', $request, $psr);
        }

        return $psr;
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
     * What an answer the SDK throws as refused is: one of 4xx with a JSON body, to be read; over the rate
     * limit, a refusal for any call; any other, a refusal for a read and thrown for a call that acts.
     *
     * @param  SquareApiException  $refused  The SDK's exception, which carries the answer.
     * @param  string  $endpoint  The endpoint, for the message.
     * @param  bool  $acts  Whether the call acts at Square.
     *
     * @throws PluginFailure When a call that acts is answered with what cannot tell whether Square acted.
     * @throws PluginNonsense When a call that acts is answered with what is not JSON.
     */
    private function refusedAnswer(SquareApiException $refused, string $endpoint, bool $acts): SquareApiException|Refusal
    {
        $status = $refused->getStatusCode();
        if ($status === 429) {
            return self::refused("Square's {$endpoint} is over its rate limit.");
        }
        if ($status >= 500 || $status < 400) {
            return $acts ? throw new PluginFailure("Square answered {$endpoint} with status {$status}, which does not say whether it acted.") : self::refused("Square answered {$endpoint} with status {$status}.");
        }
        $body = $refused->getBody();
        try {
            $decoded = is_string($body) ? json_decode($body, true, 64, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $decoded = null;
        }
        if (! is_array($decoded)) {
            return $acts ? throw new PluginNonsense("Square's answer to {$endpoint} is not JSON of the form its documentation gives.") : self::refused("Square's answer to {$endpoint} is not what its documentation gives.");
        }

        return $refused;
    }

    /**
     * Whether a type error was thrown in the SDK's own code, as it reads an answer into its types.
     *
     * @param  \TypeError  $error  The error.
     */
    private static function thrownBySdk(\TypeError $error): bool
    {
        $folder = dirname((string) (new \ReflectionClass(SquareClient::class))->getFileName()).DIRECTORY_SEPARATOR;

        return str_starts_with($error->getFile(), $folder);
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
