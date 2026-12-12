<?php

declare(strict_types=1);

namespace Plugins\GoogleCalendar;

use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Firebase\JWT\JWT;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * Google's two addresses the plugin calls, as the vendor documents them, and no other: the token address,
 * which takes a JWT signed with a service account's key and answers an access token, and the Google
 * Calendar API, whose paths follow its address and which takes that token as a bearer token. Both are
 * fixed here, and never come from a setting or from the key file.
 *
 * The JWT is the one Google's service account flow gives: its header names the key's id, its claims are
 * the service account's address, the one scope, the token address, and its times from the clock given, an
 * hour apart, and it is signed RS256 by the library the server requires for it. The access token is held
 * for one call of the plugin, and never kept, cached or logged.
 *
 * Every call verifies the certificate, follows no redirect, takes HTTPS alone, and gives up past a time
 * limit and a size limit, as options Laravel's HTTP client and its library take. A call that cannot reach
 * Google in time is a time-out fault, and an answer cut off past the size limit a plugin failure. Of an
 * error's body only Google's reason, of a name's form, is read; nothing else of an answer goes into a
 * refusal, a fault or the log. Neither the key, the JWT nor the token is ever in one.
 */
final readonly class GoogleCalendarApi
{
    /** Google's token address, which is also the JWT's audience. */
    public const string TOKEN_ADDRESS = 'https://oauth2.googleapis.com/token';

    /** The Google Calendar API's address; a path such as `calendars/{calendarId}/events` follows it. */
    public const string ADDRESS = 'https://www.googleapis.com/calendar/v3/';

    /** The one scope asked for: the events of the calendars shared with the service account. */
    public const string SCOPE = 'https://www.googleapis.com/auth/calendar.events';

    /** The grant the token address takes for a signed JWT. */
    public const string GRANT_TYPE = 'urn:ietf:params:oauth:grant-type:jwt-bearer';

    /** The seconds a JWT is good for, the most Google takes. */
    public const int TOKEN_SECONDS = 3600;

    /** The most seconds one request may take, inside the registry's limit on one plugin call. */
    public const int TIMEOUT_SECONDS = 10;

    /** The largest answer taken. */
    public const int MAXIMUM_BYTES = 1_000_000;

    /** What a name of Google's for an error looks like. */
    private const string REASON = '/^[A-Za-z_]{1,60}$/';

    /**
     * @param  Factory  $http  Laravel's HTTP client.
     */
    public function __construct(private Factory $http) {}

    /**
     * An access token for the service account, for one call of the plugin.
     *
     * @param  GoogleCalendarSettings  $settings  The settings, whose key is taken.
     * @param  \DateTimeImmutable  $now  The time now, from the clock.
     * @return string|Refusal The access token; a refusal with code `unavailable` when Google refuses the
     *                        key or does not answer as its documentation gives.
     *
     * @throws PluginTimedOut When Google cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    public function token(GoogleCalendarSettings $settings, \DateTimeImmutable $now): string|Refusal
    {
        $issuedAt = $now->getTimestamp();
        $assertion = JWT::encode([
            'iss' => (string) $settings->clientEmail,
            'scope' => self::SCOPE,
            'aud' => self::TOKEN_ADDRESS,
            'iat' => $issuedAt,
            'exp' => $issuedAt + self::TOKEN_SECONDS,
        ], (string) $settings->privateKey, 'RS256', $settings->privateKeyId);
        $response = $this->send(static fn (PendingRequest $request): Response => $request->asForm()->post(self::TOKEN_ADDRESS, ['grant_type' => self::GRANT_TYPE, 'assertion' => $assertion]));
        $body = self::decoded($response);
        if ($response->status() !== 200) {
            $error = is_array($body) && is_string($body['error'] ?? null) && preg_match(self::REASON, $body['error']) === 1 ? $body['error'] : null;
            if ($error === null && $response->serverError()) {
                return self::refused("Google's token address answered with status {$response->status()}.");
            }

            return self::refused('Google refused the service account\'s key ('.($error ?? 'an error with no name').'). Check the key in the plugin\'s settings, and that it is not disabled or deleted in Google Cloud.');
        }
        $token = is_array($body) ? ($body['access_token'] ?? null) : null;

        return is_string($token) && $token !== '' ? $token : self::refused('Google\'s token address did not answer as its documentation gives.');
    }

    /**
     * Call the Google Calendar API.
     *
     * @param  string  $method  The HTTP method: GET, POST, PUT or DELETE.
     * @param  string  $path  The path after the API's address, each part of it already encoded.
     * @param  array<string, string|int>  $query  The query's parameters.
     * @param  ?array<string, mixed>  $body  The body, sent as JSON; null for none.
     * @param  string  $token  The access token.
     * @return CalendarResponse|Refusal What Google answered; a refusal with code `unavailable` when an answer
     *                                  it gave as done is not JSON.
     *
     * @throws PluginTimedOut When Google cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    public function call(string $method, string $path, array $query, ?array $body, #[\SensitiveParameter] string $token): CalendarResponse|Refusal
    {
        $address = self::ADDRESS.$path.($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        $response = $this->send(static function (PendingRequest $request) use ($method, $address, $body, $token): Response {
            $request = $request->withToken($token);

            return $body === null ? $request->send($method, $address) : $request->asJson()->send($method, $address, ['json' => $body]);
        });
        $decoded = self::decoded($response);
        if ($response->successful()) {
            if ($decoded === null && trim($response->body()) !== '') {
                return self::refused('Google Calendar\'s answer is not what its documentation gives.');
            }

            return new CalendarResponse($response->status(), $decoded ?? [], null);
        }
        $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;
        $errors = is_array($error) ? ($error['errors'] ?? null) : null;
        $first = is_array($errors) ? ($errors[0] ?? null) : null;
        $reason = is_array($first) ? ($first['reason'] ?? null) : null;

        return new CalendarResponse($response->status(), [], is_string($reason) && preg_match(self::REASON, $reason) === 1 ? $reason : null);
    }

    /**
     * Make one request, with the care every call out takes.
     *
     * @param  \Closure(PendingRequest): Response  $request  Makes the request.
     *
     * @throws PluginTimedOut When Google cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    private function send(\Closure $request): Response
    {
        $tooLarge = new \ArrayObject;
        try {
            return $request($this->http->withOptions($this->options($tooLarge))->acceptJson());
        } catch (HttpClientException|GuzzleException) {
            // The library hands back every failed transfer, the size guard's among them, as its own exception.
            throw count($tooLarge) > 0 ? new PluginFailure('Google\'s answer was larger than the plugin takes.') : new PluginTimedOut('Google Calendar could not be reached in time.');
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

                throw new \RuntimeException('Google\'s answer was larger than the plugin takes.');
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
     * The body of an answer as JSON within the size limit; null when it is not.
     *
     * @param  Response  $response  The answer.
     * @return ?array<array-key, mixed>
     */
    private static function decoded(Response $response): ?array
    {
        $body = $response->body();
        if (strlen($body) > self::MAXIMUM_BYTES) {
            throw new PluginFailure('Google\'s answer was larger than the plugin takes.');
        }
        try {
            $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * A refusal of Google's.
     *
     * @param  string  $why  What happened, for an admin; nothing of the answer's body.
     */
    private static function refused(string $why): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $why, 'The event publisher\'s outside system did not answer as its documentation gives.');
    }
}
