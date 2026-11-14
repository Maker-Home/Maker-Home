<?php

declare(strict_types=1);

namespace Providers\AffiniPay;

use App\Contracts\Capabilities\ProviderFailure;
use App\Contracts\Capabilities\ProviderTimedOut;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * The payment gateway's API, as the vendor's reference documents it, and only the calls this provider
 * makes: each is a path under one fixed address, `https://api.8am.com`, with the account's secret key as
 * the HTTP Basic user and no password, a body of JSON for a call that writes, and an answer of JSON. A
 * call the gateway refuses is answered with an HTTP status and a body whose `messages` each carry a
 * `code`, such as `card_declined` or `resource_not_found`. Only that one address is called, never one
 * from a setting or from an incoming call.
 *
 * Every call verifies the certificate, follows no redirect, takes HTTPS alone, and gives up past a time
 * limit and a size limit. A call that cannot reach the gateway in time is a time-out fault, and one whose
 * answer passes the size limit is a failure; the provider decides what every other answer means. The key
 * is never in a fault or the log.
 */
final readonly class GatewayApi
{
    /** The gateway's address; a path follows it. */
    public const string ADDRESS = 'https://api.8am.com';

    /** The most seconds one request may take, inside the registry's limit on one provider call. */
    public const int TIMEOUT_SECONDS = 10;

    /** The largest answer taken. */
    public const int MAXIMUM_BYTES = 2_000_000;

    /** What a path looks like: segments of letters, digits, dashes and underscores. */
    private const string PATH = '#^(/[A-Za-z0-9_-]{1,200})+$#';

    /**
     * The address and the authorities have defaults, so that the registry gives neither: only a test,
     * which calls a listener of its own, names them.
     *
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  string  $address  The gateway's address; {@see ADDRESS} in use.
     * @param  ?string  $authorities  The file of the authorities a certificate is verified against; null
     *                                for the system's own. A certificate is verified either way.
     * @param  int  $maximumBytes  The largest answer taken; {@see MAXIMUM_BYTES} in use.
     */
    public function __construct(
        private Factory $http,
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
     * @throws ProviderTimedOut When the gateway cannot be reached in time.
     * @throws ProviderFailure When its answer is larger than the provider takes.
     */
    public function get(string $path, array $query, #[\SensitiveParameter] string $secretKey): GatewayAnswer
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
     * @throws ProviderTimedOut When the gateway cannot be reached in time.
     * @throws ProviderFailure When its answer is larger than the provider takes.
     */
    public function post(string $path, array $body, #[\SensitiveParameter] string $secretKey): GatewayAnswer
    {
        return $this->send($path, $secretKey, static fn (PendingRequest $request, string $address): Response => $request->asJson()->post($address, $body));
    }

    /**
     * Delete something.
     *
     * @param  string  $path  The path, such as /v1/cards/{id}.
     * @param  string  $secretKey  The account's secret key.
     *
     * @throws ProviderTimedOut When the gateway cannot be reached in time.
     * @throws ProviderFailure When its answer is larger than the provider takes.
     */
    public function delete(string $path, #[\SensitiveParameter] string $secretKey): GatewayAnswer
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
     * @throws ProviderTimedOut When the gateway cannot be reached in time.
     * @throws ProviderFailure When its answer is larger than the provider takes.
     * @throws \LogicException When the path is not one.
     */
    private function send(string $path, #[\SensitiveParameter] string $secretKey, \Closure $request): GatewayAnswer
    {
        if (preg_match(self::PATH, $path) !== 1) {
            throw new \LogicException('A path of the gateway is segments of letters, digits, dashes and underscores.');
        }
        $tooLarge = new \ArrayObject;
        try {
            $response = $request($this->http->withOptions($this->options($tooLarge))->withBasicAuth($secretKey, '')->acceptJson(), $this->address.$path);
        } catch (HttpClientException|GuzzleException) {
            // The library hands back every failed transfer, the size guard's among them, as its own exception.
            throw count($tooLarge) > 0 ? new ProviderFailure('The payment gateway\'s answer was larger than the provider takes.') : new ProviderTimedOut('The payment gateway could not be reached in time.');
        }
        $body = $response->body();
        if (strlen($body) > $this->maximumBytes) {
            throw new ProviderFailure('The payment gateway\'s answer was larger than the provider takes.');
        }

        return GatewayAnswer::of($response->status(), $body);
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

                throw new \RuntimeException('The payment gateway\'s answer was larger than the provider takes.');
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
