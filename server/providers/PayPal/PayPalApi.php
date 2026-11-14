<?php

declare(strict_types=1);

namespace Providers\PayPal;

use App\Contracts\Capabilities\ProviderFailure;
use App\Contracts\Capabilities\ProviderTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * PayPal's REST API, its legacy notifications' confirmation address and its signing certificates, as
 * the vendor documents them, and only what this provider uses. Every address is one of the fixed ones
 * {@see PayPalSettings} gives for its environment; none comes from a call.
 *
 * A REST call carries an access token, got by the client credentials grant at `/v1/oauth2/token` with the
 * app's client id and secret, and kept in this object until a minute before PayPal says it runs out, or
 * until a call is answered 401, when it is got once more. It is kept nowhere else: the provider's memory
 * holds no secret. A call that moves money carries `PayPal-Request-Id`, which PayPal documents as the
 * idempotency key of a POST: a repeat answers what the first did and does nothing again.
 *
 * Every call verifies the certificate, follows no redirect, takes HTTPS alone, and gives up past a time
 * limit and a size limit. A call that cannot reach PayPal in time is a time-out fault, and one cut off
 * past the size limit a fault. An answer that is not JSON where JSON is documented is kept as an answer
 * not understood, whose status alone says whether PayPal acted. The one refusal this class gives is for
 * an access token that could not be got, before anything else is sent. No credential or token is ever in
 * a refusal, a fault or the log.
 */
final class PayPalApi
{
    /** The most seconds one request may take, inside the registry's limit on one provider call. */
    public const int TIMEOUT_SECONDS = 10;

    /** The largest answer taken. */
    public const int MAXIMUM_BYTES = 1_000_000;

    /** How long before PayPal's own end an access token stops being used, in seconds. */
    private const int TOKEN_MARGIN_SECONDS = 60;

    /** The words of a path that name what is called; every other part is an id, a token among them. */
    private const array PATH_WORDS = ['v1', 'v2', 'v3', 'oauth2', 'token', 'checkout', 'orders', 'capture', 'payments', 'captures', 'refund', 'vault', 'setup-tokens', 'payment-tokens'];

    /** The user agent a confirmation is sent with, as PayPal asks of a listener. */
    public const string USER_AGENT = 'MakerHome-PayPal-Listener';

    /** The access token got. */
    private ?string $token = null;

    /** The client id the token was got for. */
    private ?string $tokenFor = null;

    /** When the token stops being used. */
    private ?\DateTimeImmutable $tokenUntil = null;

    /**
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  ClockInterface  $clock  When a token runs out.
     */
    public function __construct(
        private readonly Factory $http,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * Call the REST API with a JSON body, or none.
     *
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     * @param  string  $method  GET, POST or DELETE.
     * @param  string  $path  The path, such as /v2/checkout/orders.
     * @param  ?array<string, mixed>  $body  The body, for a POST.
     * @param  ?string  $requestId  The idempotency key, for a POST that acts.
     * @return PayPalAnswer|Refusal The answer whatever its status; a refusal with code `unavailable` when no
     *                              token could be got, so nothing else was sent.
     *
     * @throws ProviderTimedOut When PayPal cannot be reached in time.
     * @throws ProviderFailure When its answer is cut off past the size limit.
     */
    public function json(PayPalSettings $settings, string $method, string $path, ?array $body = null, ?string $requestId = null): PayPalAnswer|Refusal
    {
        $what = $method.' '.self::shapeOf($path);
        foreach ([false, true] as $again) {
            $token = $this->token($settings, $again);
            if ($token instanceof Refusal) {
                return $token;
            }
            $response = $this->send($what, function (PendingRequest $request) use ($settings, $method, $path, $body, $requestId, $token): Response {
                $request = $request->withToken($token)->acceptJson();
                if ($requestId !== null) {
                    $request = $request->withHeaders(['PayPal-Request-Id' => $requestId]);
                }
                if ($body === []) {
                    // An empty object, which PayPal documents for a capture, and not an empty list.
                    return $request->withBody('{}', 'application/json')->post($settings->api().$path);
                }
                if ($body !== null) {
                    $request = $request->asJson();
                }

                return match ($method) {
                    'POST' => $request->post($settings->api().$path, $body ?? []),
                    'DELETE' => $request->delete($settings->api().$path),
                    default => $request->get($settings->api().$path),
                };
            });
            if ($response->status() !== 401 || $again) {
                return self::answerOf($response, $what);
            }
            $this->token = null;
        }

        throw new \LogicException('A call is made at most twice.');
    }

    /**
     * An access token for the app, the one kept unless asked fresh.
     *
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     * @param  bool  $fresh  Whether to get one whatever is kept.
     * @return string|Refusal A refusal with code `unavailable` when PayPal refuses the credentials or fails.
     *
     * @throws ProviderTimedOut When PayPal cannot be reached in time.
     * @throws ProviderFailure When its answer is cut off past the size limit.
     */
    public function token(PayPalSettings $settings, bool $fresh = false): string|Refusal
    {
        $now = $this->clock->now();
        if (! $fresh && $this->token !== null && $this->tokenFor === $settings->clientId && $this->tokenUntil !== null && $this->tokenUntil > $now) {
            return $this->token;
        }
        $this->token = null;
        $clientId = (string) $settings->clientId;
        $secret = (string) $settings->clientSecret;
        $response = $this->send('the access token', static fn (PendingRequest $request): Response => $request->withBasicAuth($clientId, $secret)->acceptJson()->asForm()->post($settings->api().'/v1/oauth2/token', ['grant_type' => 'client_credentials']));
        $answer = self::answerOf($response, 'the access token');
        $token = $answer->body['access_token'] ?? null;
        $seconds = $answer->body['expires_in'] ?? null;
        if ($answer->status !== 400 && $answer->status !== 401 && ! $answer->succeeded()) {
            return $answer->unavailable('the access token');
        }
        if (! $answer->succeeded()) {
            return new Refusal(RefusalCode::Unavailable, 'PayPal refused the app\'s client id and secret (status '.$answer->status.'). Check them on the provider\'s settings, and that they are for the environment set.', 'The payment company refused the provider\'s credentials.');
        }
        if (! is_string($token) || preg_match('/^[\x21-\x7E]{10,4000}$/', $token) !== 1 || ! is_int($seconds) || $seconds <= self::TOKEN_MARGIN_SECONDS) {
            return new Refusal(RefusalCode::Unavailable, 'PayPal\'s answer for an access token is not what its documentation gives.', 'The payment company did not answer as its documentation gives.');
        }
        $this->token = $token;
        $this->tokenFor = $settings->clientId;
        $this->tokenUntil = $now->modify('+'.($seconds - self::TOKEN_MARGIN_SECONDS).' seconds');

        return $token;
    }

    /**
     * Send a legacy notification back to PayPal exactly as it came, after `cmd=_notify-validate&`, and
     * read PayPal's word on it.
     *
     * @param  string  $address  The confirmation address of the environment set.
     * @param  string  $body  The notification's body, byte for byte.
     * @return array{status: int, word: string} The status and the start of the answer's text, trimmed.
     *
     * @throws ProviderTimedOut When PayPal cannot be reached in time.
     * @throws ProviderFailure When its answer is cut off past the size limit.
     */
    public function confirmLegacy(string $address, #[\SensitiveParameter] string $body): array
    {
        $sent = 'cmd=_notify-validate&'.$body;
        $response = $this->send('the confirmation of a legacy notification', static fn (PendingRequest $request): Response => $request
            ->withUserAgent(self::USER_AGENT)
            ->withBody($sent, 'application/x-www-form-urlencoded')
            ->post($address));

        return ['status' => $response->status(), 'word' => trim(substr($response->body(), 0, 100))];
    }

    /**
     * Fetch a signing certificate.
     *
     * @param  string  $address  Its address, on the certificate host of the environment set.
     * @return array{status: int, body: string} The status and the body.
     *
     * @throws ProviderTimedOut When PayPal cannot be reached in time.
     * @throws ProviderFailure When its answer is cut off past the size limit.
     */
    public function certificate(string $address): array
    {
        $response = $this->send('a signing certificate', static fn (PendingRequest $request): Response => $request->get($address));

        return ['status' => $response->status(), 'body' => $response->body()];
    }

    /**
     * A path as a fault names it: each id in it, a saved account's token among them, written `{id}`.
     *
     * @param  string  $path  The path, such as /v3/vault/payment-tokens/8kk8451t.
     */
    public static function shapeOf(string $path): string
    {
        return implode('/', array_map(static fn (string $part): string => $part === '' || in_array($part, self::PATH_WORDS, true) ? $part : '{id}', explode('/', $path)));
    }

    /**
     * Make one request, with the care every call out takes.
     *
     * @param  string  $what  What it is, for a fault.
     * @param  \Closure(PendingRequest): Response  $request  Makes the request.
     *
     * @throws ProviderTimedOut When PayPal cannot be reached in time.
     * @throws ProviderFailure When its answer is cut off past the size limit.
     */
    private function send(string $what, \Closure $request): Response
    {
        $tooLarge = new \ArrayObject;
        try {
            return $request($this->http->withOptions($this->options($tooLarge)));
        } catch (HttpClientException|GuzzleException) {
            // The library hands back every failed transfer, the size guard's among them, as its own exception.
            throw count($tooLarge) > 0 ? new ProviderFailure("PayPal's answer to {$what} was larger than the provider takes.") : new ProviderTimedOut("PayPal could not be reached in time for {$what}.");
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

                throw new \RuntimeException('PayPal\'s answer was larger than the provider takes.');
            }
        };

        return [
            'verify' => true,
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

    /**
     * An answer as JSON: its status and its decoded body, empty for none, and kept as not understood
     * when the body is not JSON.
     *
     * @param  Response  $response  The answer.
     * @param  string  $what  What was asked, for the fault.
     *
     * @throws ProviderFailure When the body is larger than the provider takes.
     */
    private static function answerOf(Response $response, string $what): PayPalAnswer
    {
        $body = $response->body();
        if (strlen($body) > self::MAXIMUM_BYTES) {
            throw new ProviderFailure("PayPal's answer to {$what} was larger than the provider takes.");
        }
        if (trim($body) === '') {
            return new PayPalAnswer($response->status(), []);
        }
        try {
            $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $decoded = null;
        }

        return is_array($decoded) ? new PayPalAnswer($response->status(), $decoded) : new PayPalAnswer($response->status(), [], false);
    }
}
