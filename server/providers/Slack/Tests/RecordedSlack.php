<?php

declare(strict_types=1);

namespace Providers\Slack\Tests;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Providers\Slack\SlackApi;

/**
 * Slack's Web API as the vendor's method references document it, faked in Laravel's HTTP client from
 * recorded shapes: `auth.test`, `chat.postMessage` (JSON in, answering the channel and the message's
 * `ts`, a direct message under the id of the app's conversation with the account) and
 * `users.lookupByEmail` (a form in, answering the account or `users_not_found`). Every answer is HTTP
 * 200 with `ok`, and `error` when it is false; a token it did not issue is `invalid_auth`; over the limit
 * it answers 429 with `Retry-After`. Every request is kept, and nothing leaves the process.
 */
final class RecordedSlack
{
    /** The bot token the workspace issued. */
    public const string TOKEN = 'xoxb-1234567890-0987654321-AbCdEfGhIjKlMnOpQrStUvWx';

    /** An account in the workspace. */
    public const string ACCOUNT = 'U0123ABCDE';

    /** Its email address. */
    public const string ACCOUNT_EMAIL = 'member@example.org';

    /** A deactivated account's email address. */
    public const string DEACTIVATED_EMAIL = 'gone@example.org';

    /** A channel the app is a member of. */
    public const string CHANNEL = 'C0123ABCDE';

    /** A channel the app is not a member of. */
    public const string OTHER_CHANNEL = 'C9999ZZZZZ';

    /** The HTTP client, faked. */
    public readonly Factory $http;

    /** Whether every request is answered over the limit. */
    public bool $overLimit = false;

    /** Whether every request fails to connect. */
    public bool $unreachable = false;

    /** How many messages it took. */
    private int $taken = 0;

    /**
     * Fake the client.
     */
    public function __construct()
    {
        $this->http = new Factory;
        $this->http->fake(fn (Request $request): mixed => $this->answer($request));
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
     * The requests to one method, in order.
     *
     * @param  string  $method  The method's name.
     * @return list<Request>
     */
    public function requestsTo(string $method): array
    {
        return array_values(array_filter($this->requests(), static fn (Request $request): bool => $request->url() === SlackApi::ADDRESS.$method));
    }

    /**
     * The answer to one request, as the documentation gives it.
     *
     * @param  Request  $request  The request.
     */
    private function answer(Request $request): mixed
    {
        if ($this->unreachable) {
            return Factory::failedConnection('Could not resolve host: slack.com')($request);
        }
        if ($this->overLimit) {
            return Factory::response('{"ok":false,"error":"ratelimited"}', 429, ['Content-Type' => 'application/json; charset=utf-8', 'Retry-After' => '30']);
        }
        if ($request->method() !== 'POST' || ! $request->hasHeader('Authorization', 'Bearer '.self::TOKEN)) {
            return self::json(['ok' => false, 'error' => 'invalid_auth']);
        }

        return match ($request->url()) {
            SlackApi::ADDRESS.'auth.test' => self::json(['ok' => true, 'url' => 'https://example-workspace.slack.com/', 'team' => 'Example Workspace', 'user' => 'notices', 'team_id' => 'T0123ABCDE', 'user_id' => 'U0999NOTICE', 'bot_id' => 'B0123ABCDE', 'is_enterprise_install' => false]),
            SlackApi::ADDRESS.'chat.postMessage' => $this->posted($request),
            SlackApi::ADDRESS.'users.lookupByEmail' => $this->lookedUp($request),
            default => self::json(['ok' => false, 'error' => 'unknown_method']),
        };
    }

    /**
     * The answer to chat.postMessage, which takes JSON.
     *
     * @param  Request  $request  The request.
     */
    private function posted(Request $request): mixed
    {
        if (! $request->isJson()) {
            return self::json(['ok' => false, 'error' => 'invalid_arguments']);
        }
        $data = $request->data();
        $channel = $data['channel'] ?? null;
        $text = $data['text'] ?? null;
        if (! is_string($text) || $text === '') {
            return self::json(['ok' => false, 'error' => 'no_text']);
        }
        $conversation = match ($channel) {
            self::ACCOUNT => 'D0123ABCDE',
            self::CHANNEL => self::CHANNEL,
            self::OTHER_CHANNEL => null,
            default => false,
        };
        if ($conversation === null) {
            return self::json(['ok' => false, 'error' => 'not_in_channel']);
        }
        if ($conversation === false) {
            return self::json(['ok' => false, 'error' => 'channel_not_found']);
        }
        $this->taken++;
        $ts = sprintf('1800000000.%06d', $this->taken);

        return self::json(['ok' => true, 'channel' => $conversation, 'ts' => $ts, 'message' => ['type' => 'message', 'subtype' => 'bot_message', 'text' => $text, 'ts' => $ts, 'username' => 'notices', 'bot_id' => 'B0123ABCDE']]);
    }

    /**
     * The answer to users.lookupByEmail, which takes a form.
     *
     * @param  Request  $request  The request.
     */
    private function lookedUp(Request $request): mixed
    {
        $email = $request->isForm() ? ($request->data()['email'] ?? null) : null;
        if ($email !== self::ACCOUNT_EMAIL && $email !== self::DEACTIVATED_EMAIL) {
            return self::json(['ok' => false, 'error' => 'users_not_found']);
        }
        $deactivated = $email === self::DEACTIVATED_EMAIL;

        return self::json(['ok' => true, 'user' => [
            'id' => $deactivated ? 'U0456GONEXX' : self::ACCOUNT,
            'team_id' => 'T0123ABCDE',
            'name' => 'member',
            'deleted' => $deactivated,
            'real_name' => 'Sample Member',
            'profile' => ['email' => $email, 'display_name' => 'member', 'real_name' => 'Sample Member'],
            'is_admin' => false,
            'is_bot' => false,
            'updated' => 1800000000,
        ]]);
    }

    /**
     * An answer of Slack's: HTTP 200 with JSON.
     *
     * @param  array<string, mixed>  $body  The body.
     */
    private static function json(array $body): mixed
    {
        return Factory::response((string) json_encode($body), 200, ['Content-Type' => 'application/json; charset=utf-8']);
    }
}
