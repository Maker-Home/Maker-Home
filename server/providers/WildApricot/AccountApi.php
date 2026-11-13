<?php

declare(strict_types=1);

namespace Providers\WildApricot;

use App\Contracts\Capabilities\ProviderFailure;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The account's API, as the vendor documents it: the key is exchanged for a token at the token address,
 * and the token is sent with each read; the contacts are read a page at a time, synchronously, with
 * `$top` (at most 100) and `$skip`; and the requests a minute are limited, lowest for the list of
 * contacts. Only these two fixed addresses are called, never one from a setting.
 *
 * A token is kept until shortly before it runs out, and the account it names is the one read unless a
 * number is set. Each request waits first for as long as keeps it inside the documented limit of its
 * kind: 40 a minute for the list of contacts, 400 a minute for the rest. Every call verifies the
 * certificate, follows no redirect, and gives up past a time limit and a size limit. An answer that the
 * account is over its limit, that the key is refused, or that is anything but what the documentation
 * gives, is a refusal with code `unavailable` that says which, and carries nothing of the answer's body.
 */
final class AccountApi
{
    /** Where the key is exchanged for a token. */
    public const string TOKEN_ADDRESS = 'https://oauth.wildapricot.org/auth/token';

    /** The API's address, at the version this provider reads. */
    public const string API_ADDRESS = 'https://api.wildapricot.org/v2.3';

    /** The most contacts one page holds. */
    public const int PAGE_MAXIMUM = 100;

    /** The least time between two requests for the list of contacts: 40 a minute. */
    public const int CONTACT_LIST_GAP_MICROSECONDS = 1_500_000;

    /** The least time between two other requests: 400 a minute. */
    public const int OTHER_GAP_MICROSECONDS = 150_000;

    /** How long before a token runs out a new one is asked for. */
    public const int TOKEN_MARGIN_SECONDS = 60;

    /** The most seconds one request may take, inside the registry's limit on one provider call. */
    public const int TIMEOUT_SECONDS = 20;

    /** The largest answer taken. */
    public const int MAXIMUM_BYTES = 20_000_000;

    /** @var array<string, float> When the last request of each kind was made, in seconds. */
    private array $lastRequestAt = [];

    /** The token in hand; null before one is issued. */
    private ?string $token = null;

    /** The fingerprint of the key the token was issued for. */
    private ?string $tokenKey = null;

    /** When the token runs out, in seconds. */
    private float $tokenExpiresAt = 0.0;

    /** The account the token names. */
    private ?int $tokenAccountId = null;

    /**
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  ClockInterface  $clock  The time now, for the waits and the token's end.
     * @param  Pause  $pause  Waits between requests.
     */
    public function __construct(
        private readonly Factory $http,
        private readonly ClockInterface $clock,
        private readonly Pause $pause,
    ) {}

    /**
     * The account a key's token names, asking for a token when none is in hand.
     *
     * @param  string  $apiKey  The key.
     * @return int|Refusal The account's number; a refusal with code `unavailable`.
     */
    public function account(#[\SensitiveParameter] string $apiKey): int|Refusal
    {
        $token = $this->tokenFor($apiKey);

        return $token instanceof Refusal ? $token : $token['accountId'];
    }

    /**
     * One page of the account's contacts, in the API's order.
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @param  int  $skip  How many contacts come before the page.
     * @param  int  $top  How many it holds at most, 1 to {@see PAGE_MAXIMUM}.
     * @return list<array<array-key, mixed>>|Refusal The contacts; a refusal with code `unavailable`.
     */
    public function contacts(#[\SensitiveParameter] string $apiKey, ?int $accountId, int $skip, int $top): array|Refusal
    {
        $token = $this->tokenFor($apiKey);
        if ($token instanceof Refusal) {
            return $token;
        }
        $account = $accountId ?? $token['accountId'];
        $this->paceFor('contactList', self::CONTACT_LIST_GAP_MICROSECONDS);
        $response = self::sent(fn (): Response => $this->request()->withToken($token['token'])->get(self::API_ADDRESS.'/accounts/'.$account.'/contacts', [
            '$async' => 'false',
            '$top' => min(max($top, 1), self::PAGE_MAXIMUM),
            '$skip' => max($skip, 0),
        ]));
        $answer = $this->answerOf($response, 'the list of contacts');
        if ($answer instanceof Refusal) {
            return $answer;
        }
        $rows = array_is_list($answer) ? $answer : ($answer['Contacts'] ?? null);
        if (! is_array($rows) || ! array_is_list($rows)) {
            return self::refused(isset($answer['ResultId']) ? 'The account answered the list of contacts later, which this provider does not ask for.' : 'The account\'s list of contacts is not what its documentation gives.');
        }
        $contacts = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                return self::refused('The account\'s list of contacts holds something that is not a contact.');
            }
            $contacts[] = $row;
        }

        return $contacts;
    }

    /**
     * The token for a key: the one in hand while it lasts, else a new one.
     *
     * @param  string  $apiKey  The key.
     * @return array{token: string, accountId: int}|Refusal
     */
    private function tokenFor(#[\SensitiveParameter] string $apiKey): array|Refusal
    {
        $keyPrint = hash('sha256', $apiKey);
        if ($this->token !== null && $this->tokenAccountId !== null && $this->tokenKey === $keyPrint && $this->now() < $this->tokenExpiresAt - self::TOKEN_MARGIN_SECONDS) {
            return ['token' => $this->token, 'accountId' => $this->tokenAccountId];
        }
        $this->paceFor('other', self::OTHER_GAP_MICROSECONDS);
        $response = self::sent(fn (): Response => $this->request()->withBasicAuth('APIKEY', $apiKey)->asForm()
            ->post(self::TOKEN_ADDRESS, ['grant_type' => 'client_credentials', 'scope' => 'auto']));
        $answer = $this->answerOf($response, 'the token');
        if ($answer instanceof Refusal) {
            return $answer;
        }
        $token = $answer['access_token'] ?? null;
        $expiresIn = $answer['expires_in'] ?? null;
        $permissions = $answer['Permissions'] ?? $answer['permissions'] ?? null;
        $first = is_array($permissions) && array_is_list($permissions) ? ($permissions[0] ?? null) : null;
        $accountId = is_array($first) ? ($first['AccountId'] ?? $first['accountId'] ?? null) : null;
        if (! is_string($token) || $token === '' || ! is_int($expiresIn) || ! is_int($accountId)) {
            return self::refused('The token the account issued is not what its documentation gives.');
        }
        $this->token = $token;
        $this->tokenKey = $keyPrint;
        $this->tokenExpiresAt = $this->now() + $expiresIn;
        $this->tokenAccountId = $accountId;

        return ['token' => $token, 'accountId' => $accountId];
    }

    /**
     * Wait for as long as keeps requests of a kind inside their limit, then note the request.
     *
     * @param  string  $kind  The kind of request.
     * @param  int  $gapMicroseconds  The least time between two of its kind.
     */
    private function paceFor(string $kind, int $gapMicroseconds): void
    {
        $last = $this->lastRequestAt[$kind] ?? null;
        if ($last !== null) {
            $this->pause->wait($gapMicroseconds - (int) round(($this->now() - $last) * 1_000_000));
        }
        $this->lastRequestAt[$kind] = $this->now();
    }

    /**
     * A request with the care every call out takes: the certificate verified, no redirect, HTTPS only,
     * and the time and size limits.
     */
    private function request(): PendingRequest
    {
        $guard = static function (int|float $expected, int|float $received): void {
            if ($expected > self::MAXIMUM_BYTES || $received > self::MAXIMUM_BYTES) {
                throw new ProviderFailure('The account\'s answer was larger than the provider takes.');
            }
        };

        return $this->http->withOptions([
            'verify' => true,
            'allow_redirects' => false,
            'timeout' => self::TIMEOUT_SECONDS,
            'connect_timeout' => self::TIMEOUT_SECONDS,
            'curl' => [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS],
            'on_headers' => static function (ResponseInterface $response) use ($guard): void {
                $length = $response->getHeaderLine('Content-Length');
                $guard(is_numeric($length) ? (int) $length : 0, 0);
            },
            'progress' => static function (int|float $downloadTotal, int|float $downloaded) use ($guard): void {
                $guard($downloadTotal, $downloaded);
            },
        ])->acceptJson();
    }

    /**
     * Send a request, and give back the provider's own failure where the HTTP client wrapped it: the size
     * limit is checked inside the client's callbacks, and the client hands what they throw on wrapped as a
     * failure to connect, which the guard would record as the call timing out.
     *
     * @param  \Closure(): Response  $send  The request.
     *
     * @throws ProviderFailure When a callback refused the answer.
     */
    private static function sent(\Closure $send): Response
    {
        try {
            return $send();
        } catch (\Throwable $thrown) {
            for ($cause = $thrown; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof ProviderFailure) {
                    throw $cause;
                }
            }
            throw $thrown;
        }
    }

    /**
     * The body of an answer, when it is a whole answer of JSON within the size limit.
     *
     * @param  Response  $response  The answer.
     * @param  string  $what  What was asked for, for the message.
     * @return array<array-key, mixed>|Refusal
     */
    private function answerOf(Response $response, string $what): array|Refusal
    {
        $status = $response->status();
        if ($status === 429) {
            return self::refused("The account is over its limit of requests a minute; {$what} was not read.");
        }
        if ($status === 401 || $status === 403) {
            return self::refused("The account refused the key for {$what}.");
        }
        if ($status !== 200) {
            return self::refused("The account answered {$what} with status {$status}.");
        }
        $body = $response->body();
        if (strlen($body) > self::MAXIMUM_BYTES) {
            return self::refused("The account's answer for {$what} was larger than the provider takes.");
        }
        try {
            $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::refused("The account's answer for {$what} is not JSON.");
        }

        return is_array($decoded) ? $decoded : self::refused("The account's answer for {$what} is not what its documentation gives.");
    }

    /**
     * The time now, in seconds with their fraction.
     */
    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }

    /**
     * A refusal of the account's.
     *
     * @param  string  $why  What happened, for an admin; nothing of the answer's body.
     */
    private static function refused(string $why): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $why, 'The import source\'s outside system did not answer as its documentation gives.');
    }
}
