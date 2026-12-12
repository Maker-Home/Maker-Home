<?php

declare(strict_types=1);

namespace Plugins\AffiniPay;

use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginTimedOut;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * The payment gateway's API, as the vendor's reference documents it, and only the calls this plugin
 * makes: each is a path under one fixed address, `https://api.8am.com`, with the account's secret key as
 * the HTTP Basic user and no password, a body of JSON for a call that writes, and an answer of JSON. A
 * call the gateway refuses is answered with an HTTP status and a body whose `messages` each carry a
 * `code`, such as `card_declined` or `resource_not_found`. Only that one address is called, never one
 * from a setting or from an incoming call.
 *
 * Every call verifies the certificate, follows no redirect, takes HTTPS alone, and gives up past a time
 * limit and a size limit. A call that cannot reach the gateway in time is a time-out fault, and one whose
 * answer passes the size limit is a failure; the plugin decides what every other answer means. A transfer
 * that failed is logged at warning with the type of its failure and its cURL error number alone, so a
 * certificate that does not verify, which can mean the call was intercepted, is told apart from an
 * outage in the log, while the fault keeps its fixed words. The key and the address are never in a fault
 * or the log.
 */
final readonly class GatewayApi
{
    /** The gateway's address; a path follows it. */
    public const string ADDRESS = 'https://api.8am.com';

    /** The most seconds one request may take, inside the registry's limit on one plugin call. */
    public const int TIMEOUT_SECONDS = 10;

    /** The largest answer taken. */
    public const int MAXIMUM_BYTES = 2_000_000;

    /** What a path looks like: segments of letters, digits, dashes and underscores. */
    private const string PATH = '#^(/[A-Za-z0-9_-]{1,200})+\z#';

    /**
     * The address and the authorities have defaults, so that the registry gives neither: only a test,
     * which calls a listener of its own, names them.
     *
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  LoggerInterface  $log  The log, for a transfer that failed.
     * @param  string  $address  The gateway's address; {@see ADDRESS} in use.
     * @param  ?string  $authorities  The file of the authorities a certificate is verified against; null
     *                                for the system's own. A certificate is verified either way.
     * @param  int  $maximumBytes  The largest answer taken; {@see MAXIMUM_BYTES} in use.
     */
    public function __construct(
        private Factory $http,
        private LoggerInterface $log,
        private string $address = self::ADDRESS,
        private ?string $authorities = null,
        private int $maximumBytes = self::MAXIMUM_BYTES,
    ) {}

    /**
     * Read something.
     *
     * @param  string  $path  The path, such as /v1/merchant.
     * @param  array<string, string|int>  $query  Its query.
     * @param  string  $secretKey  The account's secret key.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginFailure When its answer is larger than the plugin takes.
     */
    public function get(string $path, array $query, #[\SensitiveParameter] string $secretKey): GatewayResponse
    {
        return $this->send($path, $secretKey, static fn (PendingRequest $request, string $address): Response => $request->get($address, $query));
    }

    /**
     * Ask the gateway to do something, with a body of JSON.
     *
     * @param  string  $path  The path, such as /v1/charges.
     * @param  array<string, mixed>  $body  The body.
     * @param  string  $secretKey  The account's secret key.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginFailure When its answer is larger than the plugin takes.
     */
    public function post(string $path, array $body, #[\SensitiveParameter] string $secretKey): GatewayResponse
    {
        return $this->send($path, $secretKey, static fn (PendingRequest $request, string $address): Response => $request->asJson()->post($address, $body));
    }

    /**
     * Delete something.
     *
     * @param  string  $path  The path, such as /v1/cards/{id}.
     * @param  string  $secretKey  The account's secret key.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginFailure When its answer is larger than the plugin takes.
     */
    public function delete(string $path, #[\SensitiveParameter] string $secretKey): GatewayResponse
    {
        return $this->send($path, $secretKey, static fn (PendingRequest $request, string $address): Response => $request->delete($address));
    }

    /**
     * Make one request, with the care every call out takes.
     *
     * @param  string  $path  The path.
     * @param  string  $secretKey  The key, which only the request carries.
     * @param  \Closure(PendingRequest, string): Response  $request  Makes the request.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginFailure When its answer is larger than the plugin takes.
     * @throws \LogicException When the path is not one.
     */
    private function send(string $path, #[\SensitiveParameter] string $secretKey, \Closure $request): GatewayResponse
    {
        if (preg_match(self::PATH, $path) !== 1) {
            throw new \LogicException('A path of the gateway is segments of letters, digits, dashes and underscores.');
        }
        $tooLarge = new \ArrayObject;
        try {
            $response = $request($this->http->withOptions($this->options($tooLarge))->withBasicAuth($secretKey, '')->acceptJson(), $this->address.$path);
        } catch (HttpClientException|GuzzleException $failed) {
            // The library hands back every failed transfer, the size guard's among them, as its own exception.
            if (count($tooLarge) > 0) {
                throw new PluginFailure('The payment gateway\'s answer was larger than the plugin takes.');
            }
            $this->log->warning('A transfer to the payment gateway failed', self::failureOf($failed));

            throw new PluginTimedOut('The payment gateway could not be reached in time.');
        }
        $body = $response->body();
        if (strlen($body) > $this->maximumBytes) {
            throw new PluginFailure('The payment gateway\'s answer was larger than the plugin takes.');
        }

        return GatewayResponse::of($response->status(), $body);
    }

    /**
     * What is logged of a transfer that failed: the type of the library's failure and the cURL error
     * number its message begins with, and nothing else of the message, which names the address.
     *
     * @param  \Throwable  $failed  What the client threw.
     * @return array{failure: string, curlError: ?int}
     */
    private static function failureOf(\Throwable $failed): array
    {
        $cause = $failed;
        for ($inner = $failed; $inner !== null; $inner = $inner->getPrevious()) {
            if ($inner instanceof GuzzleException) {
                $cause = $inner;
            }
        }
        $type = strrchr('\\'.$cause::class, '\\');

        return [
            'failure' => substr($type === false ? $cause::class : $type, 1),
            'curlError' => preg_match('/^cURL error (\d{1,4}):/', $cause->getMessage(), $match) === 1 ? (int) $match[1] : null,
        ];
    }

    /**
     * The client's options: the certificate verified, no redirect, HTTPS only, and the two limits.
     *
     * @param  \ArrayObject<int, true>  $tooLarge  Gains an entry when the answer passes the size limit.
     * @return array<string, mixed>
     */
    private function options(\ArrayObject $tooLarge): array
    {
        $limit = $this->maximumBytes;
        $guard = static function (int|float $expected, int|float $received) use ($tooLarge, $limit): void {
            if ($expected > $limit || $received > $limit) {
                $tooLarge->append(true);

                throw new \RuntimeException('The payment gateway\'s answer was larger than the plugin takes.');
            }
        };

        return [
            'verify' => $this->authorities ?? true,
            'allow_redirects' => false,
            'protocols' => ['https'],
            'timeout' => self::TIMEOUT_SECONDS,
            'connect_timeout' => self::TIMEOUT_SECONDS,
            'on_headers' => static function (ResponseInterface $response) use ($guard): void {
                $length = $response->getHeaderLine('Content-Length');
                $guard(is_numeric($length) ? (int) $length : 0, 0);
            },
            'progress' => static function (int|float $downloadTotal, int|float $downloaded) use ($guard): void {
                $guard($downloadTotal, $downloaded);
            },
        ];
    }
}
