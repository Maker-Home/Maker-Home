<?php

declare(strict_types=1);

namespace Plugins\Slack\Tests;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Plugins\Slack\SlackApi;

/**
 * Slack's Web API as the vendor's method references document it, faked in Laravel's HTTP client from
 * the shapes a workspace kept for testing answered, field for field, every id and value made up:
 * `auth.test`, `chat.postMessage` (JSON in, answering the channel, the message's `ts` and the message as
 * posted with the blocks it was given, a direct message under the id of the app's conversation with the
 * account) and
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

    /** The seconds the answer over the limit says to wait, in its Retry-After header; null for none. */
    public ?string $retryAfter = '30';

    /** The error every post is refused with; null for none. */
    public ?string $postError = null;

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
            return Factory::response('{"ok":false,"error":"ratelimited"}', 429, ['Content-Type' => 'application/json; charset=utf-8', ...($this->retryAfter === null ? [] : ['Retry-After' => $this->retryAfter])]);
        }
        if ($request->method() !== 'POST' || ! $request->hasHeader('Authorization', 'Bearer '.self::TOKEN)) {
            return self::json(['ok' => false, 'error' => 'invalid_auth']);
        }

        return match ($request->url()) {
            SlackApi::ADDRESS.'auth.test' => self::json(['ok' => true, 'url' => 'https://example-workspace.slack.com/', 'team' => 'Example Workspace', 'user' => 'notices', 'team_id' => 'T0123ABCDE', 'user_id' => 'U0999NOTICE', 'bot_id' => 'B0123ABCDE', 'enterprise_id' => 'E0123ABCDE', 'is_enterprise_install' => false]),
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
        if ($this->postError !== null) {
            return self::json(['ok' => false, 'error' => $this->postError]);
        }
        if ($conversation === null) {
            return self::json(['ok' => false, 'error' => 'not_in_channel']);
        }
        if ($conversation === false) {
            return self::json(['ok' => false, 'error' => 'channel_not_found']);
        }
        $this->taken++;
        $ts = sprintf('1800000000.%06d', $this->taken);
        $message = ['user' => 'U0999NOTICE', 'type' => 'message', 'ts' => $ts, 'bot_id' => 'B0123ABCDE', 'app_id' => 'A0123ABCDE', 'text' => $text, 'team' => 'T0123ABCDE', 'bot_profile' => [
            'id' => 'B0123ABCDE',
            'deleted' => false,
            'name' => 'Notices',
            'updated' => 1800000000,
            'app_id' => 'A0123ABCDE',
            'user_id' => 'U0999NOTICE',
            'icons' => ['image_36' => 'https://a.slack-edge.com/img/plugins/app/bot_36.png', 'image_48' => 'https://a.slack-edge.com/img/plugins/app/bot_48.png', 'image_72' => 'https://a.slack-edge.com/img/plugins/app/service_72.png'],
            'team_id' => 'T0123ABCDE',
        ]];
        $blocks = $data['blocks'] ?? null;
        if (is_array($blocks)) {
            $message['blocks'] = array_map(static fn (mixed $block): mixed => is_array($block) ? ['type' => $block['type'] ?? null, 'block_id' => 'AbCd1', ...$block] : $block, $blocks);
        }
        $message['language'] = ['locale' => 'en', 'is_reliable' => true];

        return self::json(['ok' => true, 'channel' => $conversation, 'ts' => $ts, 'message' => $message]);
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

        $id = $deactivated ? 'U0456GONEXX' : self::ACCOUNT;
        $image = static fn (int $size): string => "https://avatars.slack-edge.com/sample/abcdef0123456789_{$size}.png";

        return self::json(['ok' => true, 'user' => [
            'id' => $id,
            'name' => 'sample.member',
            'is_bot' => false,
            'updated' => 1800000000,
            'is_app_user' => false,
            'team_id' => 'T0123ABCDE',
            'deleted' => $deactivated,
            'color' => '9f69e7',
            'is_email_confirmed' => true,
            'real_name' => 'Sample Member',
            'tz' => 'America/New_York',
            'tz_label' => 'Eastern Standard Time',
            'tz_offset' => -18000,
            'is_admin' => false,
            'is_owner' => false,
            'is_primary_owner' => false,
            'is_restricted' => false,
            'is_ultra_restricted' => false,
            'enterprise_user' => ['id' => $id, 'enterprise_id' => 'E0123ABCDE', 'enterprise_name' => 'Example Organization', 'is_admin' => false, 'is_owner' => false, 'is_primary_owner' => false, 'teams' => ['T0123ABCDE']],
            'who_can_share_contact_card' => 'EVERYONE',
            'profile' => [
                'real_name' => 'Sample Member',
                'display_name' => '',
                'avatar_hash' => 'g0123456789a',
                'real_name_normalized' => 'Sample Member',
                'display_name_normalized' => '',
                'image_24' => $image(24),
                'image_32' => $image(32),
                'image_48' => $image(48),
                'image_72' => $image(72),
                'image_192' => $image(192),
                'image_512' => $image(512),
                'first_name' => 'Sample',
                'last_name' => 'Member',
                'team' => 'T0123ABCDE',
                'email' => $email,
                'title' => '',
                'phone' => '',
                'skype' => '',
                'status_text' => '',
                'status_text_canonical' => '',
                'status_emoji' => '',
                'status_emoji_display_info' => [],
                'status_expiration' => 0,
            ],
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
