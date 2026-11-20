<?php

declare(strict_types=1);

namespace Plugins\GoogleCalendar\Tests;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Plugins\GoogleCalendar\GoogleCalendarApi;

/**
 * Google's token address and the Google Calendar API, faked in Laravel's HTTP client in the shapes
 * Google's reference pages give, every id and value made up. The service account's key is a key pair made
 * here for the tests alone, and the token address takes a JWT only when its RS256 signature is proven
 * with that pair's public key and its claims are the service account's, the one scope, the token address
 * and an hour from the clock's time. The calendar holds events by their ids: `events.insert` (409
 * `duplicate` for an id it holds), `events.update` (404 `notFound` for an id it does not), `events.delete`
 * (204 with no body, and 404, or 410 `deleted` where it keeps the ids of deleted events) and
 * `events.list` (by a private property, in pages, with the calendar's `summary` and `accessRole`). An
 * error is Google's shape, `error.errors[0].reason` with a message beside it that a test looks for where
 * it must not be. Every request is kept, and nothing leaves the process.
 */
final class RecordedGoogleCalendar
{
    /** The service account's address. */
    public const string CLIENT_EMAIL = 'listings@example-project.iam.gserviceaccount.com';

    /** The id of the service account's key. */
    public const string KEY_ID = '0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c';

    /** The calendar shared with the service account. */
    public const string CALENDAR_ID = 'c0ffee12example@group.calendar.google.com';

    /** The calendar's name. */
    public const string SUMMARY = 'Public events';

    /** The access token the token address issues. */
    public const string TOKEN = 'ya29.c.recorded-access-token-for-tests-only-0123456789';

    /** The words of every error's message, which no refusal, fault or log line may hold. */
    public const string ERROR_WORDS = 'Recorded error words that stay inside the answer';

    /** The HTTP client, faked. */
    public readonly Factory $http;

    /** The time the token address takes as now, in seconds since the epoch. */
    public int $now = 1800000000;

    /** The service account's access role on the calendar. */
    public string $accessRole = 'writer';

    /** The error the token address answers with, by its name; null for none. */
    public ?string $tokenError = null;

    /**
     * The status and reason every call of the Calendar API is answered with; null for none.
     *
     * @var ?array{0: int, 1: string}
     */
    public ?array $failure = null;

    /** Whether the calendar keeps the ids of deleted events, so an update of one is 410 and an insert 409. */
    public bool $keepsDeletedIds = false;

    /** Whether every request fails to connect. */
    public bool $unreachable = false;

    /** How many events one page of a list holds at most, whatever is asked. */
    public int $pageLimit = 250;

    /**
     * The events it holds, by their ids.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $events = [];

    /** @var array<string, true> The ids of the events deleted, where it keeps them. */
    private array $deletedIds = [];

    /** How many assertions the token address proved. */
    private int $proven = 0;

    /** @var ?array{private: string, public: string} The key pair, made once for every test of the run. */
    private static ?array $pair = null;

    /**
     * Fake the client.
     */
    public function __construct()
    {
        $this->http = new Factory;
        $this->http->fake(fn (Request $request): mixed => $this->answer($request));
    }

    /**
     * The service account's whole key file, as Google downloads it, with the private key made for the tests.
     */
    public static function keyFile(): string
    {
        return (string) json_encode([
            'type' => 'service_account',
            'project_id' => 'example-project',
            'private_key_id' => self::KEY_ID,
            'private_key' => self::pair()['private'],
            'client_email' => self::CLIENT_EMAIL,
            'client_id' => '123456789012345678901',
            'auth_uri' => 'https://accounts.example.org/o/oauth2/auth',
            'token_uri' => 'https://token.example.org/token',
            'client_x509_cert_url' => 'https://certs.example.org/robot/v1/metadata/x509/listings',
            'universe_domain' => 'googleapis.com',
        ], JSON_UNESCAPED_SLASHES);
    }

    /**
     * The private key made for the tests, which a test looks for where it must not be.
     */
    public static function privateKey(): string
    {
        return self::pair()['private'];
    }

    /**
     * Every request made, in order.
     *
     * @return list<Request>
     */
    public function requests(): array
    {
        return array_values(array_map(static fn (array $pair): Request => $pair[0], $this->http->recorded()->all()));
    }

    /**
     * The requests of the Calendar API by one method, in order.
     *
     * @param  string  $method  The HTTP method.
     * @return list<Request>
     */
    public function calendarRequests(string $method): array
    {
        return array_values(array_filter($this->requests(), static fn (Request $request): bool => $request->method() === $method && str_starts_with($request->url(), GoogleCalendarApi::ADDRESS)));
    }

    /**
     * The requests to the token address, in order.
     *
     * @return list<Request>
     */
    public function tokenRequests(): array
    {
        return array_values(array_filter($this->requests(), static fn (Request $request): bool => $request->url() === GoogleCalendarApi::TOKEN_ADDRESS));
    }

    /**
     * How many assertions the token address proved by their signature and claims.
     */
    public function proven(): int
    {
        return $this->proven;
    }

    /**
     * An event deleted in the calendar by a person, not by the plugin.
     *
     * @param  string  $eventId  The event's id.
     */
    public function deleteByHand(string $eventId): void
    {
        unset($this->events[$eventId]);
        if ($this->keepsDeletedIds) {
            $this->deletedIds[$eventId] = true;
        }
    }

    /**
     * The answer to one request, as the documentation gives it.
     *
     * @param  Request  $request  The request.
     */
    private function answer(Request $request): mixed
    {
        if ($this->unreachable) {
            return Factory::failedConnection('Could not resolve host: www.googleapis.com')($request);
        }
        if ($request->url() === GoogleCalendarApi::TOKEN_ADDRESS) {
            return $this->token($request);
        }
        if (! str_starts_with($request->url(), GoogleCalendarApi::ADDRESS)) {
            return self::error(404, 'notFound');
        }
        if (! $request->hasHeader('Authorization', 'Bearer '.self::TOKEN)) {
            return self::error(401, 'authError');
        }
        if ($this->failure !== null) {
            return self::error($this->failure[0], $this->failure[1]);
        }
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if (preg_match('#^/calendar/v3/calendars/([^/]+)/events(?:/([^/]+))?$#', $path, $match) !== 1 || rawurldecode($match[1]) !== self::CALENDAR_ID) {
            return self::error(404, 'notFound');
        }
        $eventId = isset($match[2]) ? rawurldecode($match[2]) : null;
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return match (true) {
            $request->method() === 'GET' && $eventId === null => $this->listed($query),
            $request->method() === 'POST' && $eventId === null => $this->inserted($request),
            $request->method() === 'PUT' && $eventId !== null => $this->updated($eventId, $request),
            $request->method() === 'DELETE' && $eventId !== null => $this->deleted($eventId),
            default => self::error(404, 'notFound'),
        };
    }

    /**
     * The token address's answer: an access token for an assertion it proves, else `invalid_grant`.
     *
     * @param  Request  $request  The request.
     */
    private function token(Request $request): mixed
    {
        if ($this->tokenError !== null) {
            return Factory::response((string) json_encode(['error' => $this->tokenError, 'error_description' => self::ERROR_WORDS]), 400, ['Content-Type' => 'application/json; charset=utf-8']);
        }
        $data = $request->isForm() ? $request->data() : [];
        $assertion = $data['assertion'] ?? null;
        if (($data['grant_type'] ?? null) !== GoogleCalendarApi::GRANT_TYPE || ! is_string($assertion) || ! $this->proves($assertion)) {
            return Factory::response((string) json_encode(['error' => 'invalid_grant', 'error_description' => self::ERROR_WORDS]), 400, ['Content-Type' => 'application/json; charset=utf-8']);
        }
        $this->proven++;

        return self::json(200, ['access_token' => self::TOKEN, 'expires_in' => 3599, 'token_type' => 'Bearer']);
    }

    /**
     * Whether an assertion is signed RS256 by the service account's key, names that key, and claims what
     * Google's service account flow asks.
     *
     * @param  string  $assertion  The JWT.
     */
    private function proves(string $assertion): bool
    {
        $parts = explode('.', $assertion);
        if (count($parts) !== 3) {
            return false;
        }
        $decode = static fn (string $part): string => (string) base64_decode(strtr($part, '-_', '+/'), true);
        $header = json_decode($decode($parts[0]), true);
        $claims = json_decode($decode($parts[1]), true);
        if (! is_array($header) || ! is_array($claims) || openssl_verify($parts[0].'.'.$parts[1], $decode($parts[2]), self::pair()['public'], OPENSSL_ALGO_SHA256) !== 1) {
            return false;
        }

        return ($header['alg'] ?? null) === 'RS256'
            && ($header['kid'] ?? null) === self::KEY_ID
            && ($claims['iss'] ?? null) === self::CLIENT_EMAIL
            && ($claims['scope'] ?? null) === GoogleCalendarApi::SCOPE
            && ($claims['aud'] ?? null) === GoogleCalendarApi::TOKEN_ADDRESS
            && ($claims['iat'] ?? null) === $this->now
            && ($claims['exp'] ?? null) === $this->now + 3600;
    }

    /**
     * The answer to `events.list`: the events of a private property where one is asked, in pages.
     *
     * @param  array<array-key, mixed>  $query  The query's parameters.
     */
    private function listed(array $query): mixed
    {
        $events = array_values($this->events);
        $property = $query['privateExtendedProperty'] ?? null;
        if (is_string($property)) {
            [$key, $value] = array_pad(explode('=', $property, 2), 2, '');
            $events = array_values(array_filter($events, static fn (array $event): bool => ($event['extendedProperties']['private'][$key] ?? null) === $value));
        }
        $size = min((int) ($query['maxResults'] ?? 250), $this->pageLimit);
        $offset = (int) ($query['pageToken'] ?? 0);
        $page = array_slice($events, $offset, $size);
        $body = [
            'etag' => '"p33c9vtg0vjvo80o"',
            'summary' => self::SUMMARY,
            'description' => '',
            'updated' => $this->stamp(),
            'timeZone' => 'America/New_York',
            'accessRole' => $this->accessRole,
            'defaultReminders' => [],
            'items' => $page,
        ];
        if ($offset + $size < count($events)) {
            $body['nextPageToken'] = (string) ($offset + $size);
        }

        return self::json(200, $body);
    }

    /**
     * The answer to `events.insert`: the event as kept, or 409 `duplicate` for an id it holds.
     *
     * @param  Request  $request  The request.
     */
    private function inserted(Request $request): mixed
    {
        $event = $request->data();
        $id = $event['id'] ?? null;
        if (! is_string($id) || preg_match('/^[a-v0-9]{5,1024}$/', $id) !== 1) {
            return self::error(400, 'invalid');
        }
        if (isset($this->events[$id]) || isset($this->deletedIds[$id])) {
            return self::error(409, 'duplicate');
        }

        return self::json(200, $this->kept($id, $event));
    }

    /**
     * The answer to `events.update`: the event as kept, or 404 `notFound` for an id it does not hold, 410
     * `deleted` for one it keeps as deleted.
     *
     * @param  string  $eventId  The event's id.
     * @param  Request  $request  The request.
     */
    private function updated(string $eventId, Request $request): mixed
    {
        if (isset($this->deletedIds[$eventId])) {
            return self::error(410, 'deleted');
        }
        if (! isset($this->events[$eventId])) {
            return self::error(404, 'notFound');
        }

        return self::json(200, $this->kept($eventId, $request->data()));
    }

    /**
     * The answer to `events.delete`: 204 with no body, or 404 `notFound`, 410 `deleted` for one it keeps
     * as deleted.
     *
     * @param  string  $eventId  The event's id.
     */
    private function deleted(string $eventId): mixed
    {
        if (isset($this->deletedIds[$eventId])) {
            return self::error(410, 'deleted');
        }
        if (! isset($this->events[$eventId])) {
            return self::error(404, 'notFound');
        }
        $this->deleteByHand($eventId);

        return Factory::response('', 204);
    }

    /**
     * Keep an event as Google keeps it, with the fields Google adds.
     *
     * @param  string  $id  The event's id.
     * @param  array<array-key, mixed>  $event  The event as sent.
     * @return array<string, mixed> The event as Google answers it.
     */
    private function kept(string $id, array $event): array
    {
        $kept = [
            'etag' => '"3181161784712000"',
            'htmlLink' => 'https://www.google.com/calendar/event?eid='.rtrim(base64_encode($id.' '.self::CALENDAR_ID), '='),
            'created' => $this->stamp(),
            'updated' => $this->stamp(),
            'creator' => ['email' => self::CLIENT_EMAIL],
            'organizer' => ['email' => self::CALENDAR_ID, 'displayName' => self::SUMMARY, 'self' => true],
            'iCalUID' => $id.'@google.com',
            'sequence' => 0,
            'eventType' => 'default',
            ...$event,
            'id' => $id,
        ];
        $this->events[$id] = $kept;

        return $kept;
    }

    /**
     * The time the token address takes as now, as Google writes a time it kept something.
     */
    private function stamp(): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z', $this->now);
    }

    /**
     * An error in Google's shape.
     *
     * @param  int  $status  The HTTP status.
     * @param  string  $reason  The reason.
     */
    private static function error(int $status, string $reason): mixed
    {
        return self::json($status, ['error' => ['errors' => [['domain' => 'global', 'reason' => $reason, 'message' => self::ERROR_WORDS]], 'code' => $status, 'message' => self::ERROR_WORDS]]);
    }

    /**
     * An answer of JSON.
     *
     * @param  int  $status  The HTTP status.
     * @param  array<string, mixed>  $body  The body.
     */
    private static function json(int $status, array $body): mixed
    {
        return Factory::response((string) json_encode($body, JSON_UNESCAPED_SLASHES), $status, ['Content-Type' => 'application/json; charset=UTF-8']);
    }

    /**
     * The key pair made for the tests, once for the run.
     *
     * @return array{private: string, public: string}
     */
    private static function pair(): array
    {
        if (self::$pair === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            if ($key === false || ! openssl_pkey_export($key, $private)) {
                throw new \RuntimeException('The tests\' key pair could not be made.');
            }
            $details = openssl_pkey_get_details($key);
            self::$pair = ['private' => (string) $private, 'public' => is_array($details) ? (string) $details['key'] : ''];
        }

        return self::$pair;
    }
}
