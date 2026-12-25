<?php

declare(strict_types=1);

namespace Plugins\Slack\Tests;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Plugins\Slack\SlackApi;

/**
 * Slack's Web API as the vendor's method references document it, faked in Laravel's HTTP client from
 * the shapes a workspace kept for testing answered, field for field, every id and value made up.
 *
 * It answers `auth.test`, `chat.postMessage` (JSON in, answering the channel, the message's `ts` and the message as
 * posted with the blocks it was given, a direct message under the id of the app's conversation with the
 * account) and
 * `users.lookupByEmail` (a form in, answering the account or `users_not_found`), and the methods of a
 * channel's members: `conversations.list` (two pages, the general channel, one shared outside and a
 * private one among them), `.create`, `.join` (a warning when the app is already in the channel),
 * `.info`, `.members`, `.invite` (with `force`, an `errors` list naming each account refused) and
 * `.kick`, each keeping the members it changed; and a channel's description: `.info` answers its
 * `purpose` as `value`, `creator` and `last_set`, and `.setPurpose` (JSON in) stores the value as sent,
 * refusing a channel the app is not a member of and a value past 250 characters, and answers it as the
 * page's example does, a plain string. Every answer is HTTP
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

    /** The app's direct message with {@see ACCOUNT}, where a message to the account is posted. */
    public const string DIRECT = 'D0123ABCDE';

    /** A channel the app is not a member of. */
    public const string OTHER_CHANNEL = 'C9999ZZZZZ';

    /** Another account in the workspace, not in any channel at first. */
    public const string OTHER_ACCOUNT = 'U0456OTHERX';

    /** The workspace's general channel. */
    public const string GENERAL = 'C0001GENERAL';

    /** A channel shared with another organization. */
    public const string SHARED = 'C0002SHARED';

    /** A private channel the app is a member of. */
    public const string PRIVATE = 'G0003PRIVATE';

    /** The app's own account. */
    public const string APP_ACCOUNT = 'U0999NOTICE';

    /** The cursor of the second page of channels. */
    public const string SECOND_PAGE = 'dGVhbTpDMDAwMlNIQVJFRA==';

    /** The HTTP client, faked. */
    public readonly Factory $http;

    /** Whether every request is answered over the limit. */
    public bool $overLimit = false;

    /** The seconds the answer over the limit says to wait, in its Retry-After header; null for none. */
    public ?string $retryAfter = '30';

    /** The error every post is refused with; null for none. */
    public ?string $postError = null;

    /** Whether the second page of channels says another follows it, without end, as a workspace with more channels than are read. */
    public bool $endlessChannels = false;

    /** Whether every request fails to connect. */
    public bool $unreachable = false;

    /** What happens as each request is answered, such as a clock moving on as a slow answer's would; null for nothing. */
    public ?\Closure $onRequest = null;

    /**
     * The error a method is refused with, by the method's name.
     *
     * @var array<string, string>
     */
    public array $methodErrors = [];

    /**
     * The error an invitation of one account is refused with, by the account's id.
     *
     * @var array<string, string>
     */
    public array $inviteRefused = [];

    /** Whether a refused account is left unnamed in `errors`, as Slack leaves a person who is not in an Enterprise Grid organization. */
    public bool $inviteRefusesUnnamed = false;

    /**
     * Each channel's members, by its id.
     *
     * @var array<string, list<string>>
     */
    public array $members = [
        self::CHANNEL => [self::APP_ACCOUNT, self::ACCOUNT],
        self::OTHER_CHANNEL => [self::ACCOUNT],
        self::GENERAL => [self::APP_ACCOUNT, self::ACCOUNT, self::OTHER_ACCOUNT],
        self::SHARED => [self::APP_ACCOUNT],
        self::PRIVATE => [self::APP_ACCOUNT],
    ];

    /**
     * Each channel's description as stored, by its id; a channel not here has none.
     *
     * @var array<string, string>
     */
    public array $purposes = [];

    /** How many messages it took. */
    private int $taken = 0;

    /**
     * Fake the client.
     */
    public function __construct()
    {
        $this->http = new Factory;
        $this->http->fake(fn (Request $request): mixed => $this->respond($request));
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
        return array_values(array_filter($this->requests(), static fn (Request $request): bool => $request->url() === SlackApi::URL.$method));
    }

    /**
     * The answer to one request, as the documentation gives it.
     *
     * @param  Request  $request  The request.
     */
    private function respond(Request $request): mixed
    {
        if ($this->onRequest !== null) {
            ($this->onRequest)($request);
        }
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
            SlackApi::URL.'auth.test' => self::json(['ok' => true, 'url' => 'https://example-workspace.slack.com/', 'team' => 'Example Workspace', 'user' => 'notices', 'team_id' => 'T0123ABCDE', 'user_id' => 'U0999NOTICE', 'bot_id' => 'B0123ABCDE', 'enterprise_id' => 'E0123ABCDE', 'is_enterprise_install' => false]),
            SlackApi::URL.'chat.postMessage' => $this->posted($request),
            SlackApi::URL.'users.lookupByEmail' => $this->lookedUp($request),
            SlackApi::URL.'conversations.list',
            SlackApi::URL.'conversations.create',
            SlackApi::URL.'conversations.join',
            SlackApi::URL.'conversations.info',
            SlackApi::URL.'conversations.members',
            SlackApi::URL.'conversations.invite',
            SlackApi::URL.'conversations.kick',
            SlackApi::URL.'conversations.setPurpose' => $this->conversation(substr($request->url(), strlen(SlackApi::URL)), $request),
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
            self::ACCOUNT, self::DIRECT => self::DIRECT,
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
     * The answer to a method of a channel's members: a form in for one that reads, JSON for one that
     * writes, as the plugin sends them.
     *
     * @param  string  $method  The method's name.
     * @param  Request  $request  The request.
     */
    private function conversation(string $method, Request $request): mixed
    {
        $reads = in_array($method, ['conversations.list', 'conversations.info', 'conversations.members'], true);
        if ($reads ? ! $request->isForm() : ! $request->isJson()) {
            return self::json(['ok' => false, 'error' => 'invalid_arguments']);
        }
        $error = $this->methodErrors[$method] ?? null;
        if (is_string($error)) {
            return self::json(['ok' => false, 'error' => $error]);
        }
        $data = $request->data();
        $channel = is_string($data['channel'] ?? null) ? $data['channel'] : '';
        if ($method !== 'conversations.list' && $method !== 'conversations.create' && ! isset($this->members[$channel])) {
            return self::json(['ok' => false, 'error' => 'channel_not_found']);
        }

        return match ($method) {
            'conversations.list' => $this->listed($data),
            'conversations.create' => $this->created($data),
            'conversations.join' => $this->joined($channel),
            'conversations.info' => self::json(['ok' => true, 'channel' => $this->channelObject($channel, in_array(self::APP_ACCOUNT, $this->members[$channel], true))]),
            'conversations.setPurpose' => $this->purposeSet($channel, $data),
            'conversations.members' => $this->listedMembers($channel, $data),
            'conversations.invite' => $this->invited($channel, $data),
            default => $this->kicked($channel, $data),
        };
    }

    /**
     * The answer to conversations.list: archived channels are left out by Slack, so none is answered,
     * and the channels come in two pages.
     *
     * @param  array<array-key, mixed>  $data  The arguments.
     */
    private function listed(array $data): mixed
    {
        if (($data['types'] ?? null) !== 'public_channel,private_channel' || ($data['exclude_archived'] ?? null) !== 'true') {
            return self::json(['ok' => false, 'error' => 'invalid_arguments']);
        }
        $cursor = $data['cursor'] ?? null;
        if ($cursor !== null && $cursor !== self::SECOND_PAGE) {
            return self::json(['ok' => false, 'error' => 'invalid_cursor']);
        }
        $page = $cursor === null ? [self::GENERAL, self::CHANNEL, self::OTHER_CHANNEL] : [self::SHARED, self::PRIVATE];

        return self::json(['ok' => true, 'channels' => array_map(fn (string $id): array => $this->channelObject($id, in_array(self::APP_ACCOUNT, $this->members[$id] ?? [], true)), $page), 'response_metadata' => ['next_cursor' => $cursor === null || $this->endlessChannels ? self::SECOND_PAGE : '']]);
    }

    /**
     * The answer to conversations.create: a name of Slack's form not taken makes the channel, with the app in it.
     *
     * @param  array<array-key, mixed>  $data  The arguments.
     */
    private function created(array $data): mixed
    {
        $name = $data['name'] ?? null;
        if (! is_string($name) || preg_match('/^[a-z0-9_-]{1,80}$/', $name) !== 1) {
            return self::json(['ok' => false, 'error' => 'invalid_name_specials']);
        }
        if (in_array($name, ['general', 'workshop', 'outside', 'partners', 'admins'], true)) {
            return self::json(['ok' => false, 'error' => 'name_taken']);
        }
        $private = ($data['is_private'] ?? false) === true;
        $id = ($private ? 'G' : 'C').'0777'.strtoupper(substr(md5($name), 0, 6));
        $this->members[$id] = [self::APP_ACCOUNT];

        return self::json(['ok' => true, 'channel' => [...$this->channelObject($id, true), 'name' => $name, 'name_normalized' => $name, 'is_private' => $private, 'is_group' => $private, 'is_channel' => ! $private]]);
    }

    /**
     * The answer to conversations.join: a public channel is joined, with a warning when the app is
     * already in it; a private one cannot be.
     *
     * @param  string  $channel  The channel's id.
     */
    private function joined(string $channel): mixed
    {
        if (str_starts_with($channel, 'G')) {
            return self::json(['ok' => false, 'error' => 'method_not_supported_for_channel_type']);
        }
        $already = in_array(self::APP_ACCOUNT, $this->members[$channel], true);
        if (! $already) {
            $this->members[$channel][] = self::APP_ACCOUNT;
        }

        return self::json(['ok' => true, 'channel' => $this->channelObject($channel, true), ...($already ? ['warning' => 'already_in_channel', 'response_metadata' => ['warnings' => ['already_in_channel']]] : [])]);
    }

    /**
     * The answer to conversations.members, one account a page so that a test reads more than one.
     *
     * @param  string  $channel  The channel's id.
     * @param  array<array-key, mixed>  $data  The arguments.
     */
    private function listedMembers(string $channel, array $data): mixed
    {
        $members = $this->members[$channel];
        $cursor = $data['cursor'] ?? null;
        $at = $cursor === null ? 0 : (int) base64_decode(substr((string) $cursor, 5), true);
        if ($cursor !== null && (! str_starts_with((string) $cursor, 'dXNlc') || $at < 1 || $at >= count($members))) {
            return self::json(['ok' => false, 'error' => 'invalid_cursor']);
        }
        $next = $at + 1 < count($members) ? 'dXNlc'.base64_encode((string) ($at + 1)) : '';

        return self::json(['ok' => true, 'members' => [$members[$at]], 'response_metadata' => ['next_cursor' => $next]]);
    }

    /**
     * The answer to conversations.invite with `force`: the app must be in the channel; each account
     * refused or already in it is named in `errors`, and the others are added.
     *
     * @param  string  $channel  The channel's id.
     * @param  array<array-key, mixed>  $data  The arguments.
     */
    private function invited(string $channel, array $data): mixed
    {
        if (! in_array(self::APP_ACCOUNT, $this->members[$channel], true)) {
            return self::json(['ok' => false, 'error' => 'not_in_channel']);
        }
        if (($data['force'] ?? null) !== true) {
            return self::json(['ok' => false, 'error' => 'invalid_arguments']);
        }
        $errors = [];
        foreach (explode(',', (string) ($data['users'] ?? '')) as $user) {
            $refused = $this->inviteRefused[$user] ?? (in_array($user, $this->members[$channel], true) ? 'already_in_channel' : null);
            if ($refused !== null) {
                $errors[] = ($this->inviteRefusesUnnamed ? [] : ['user' => $user]) + ['ok' => false, 'error' => $refused];
            } else {
                $this->members[$channel][] = $user;
            }
        }

        return self::json($errors === [] ? ['ok' => true, 'channel' => $this->channelObject($channel, true)] : ['ok' => false, 'error' => $errors[0]['error'], 'errors' => $errors]);
    }

    /**
     * The answer to conversations.kick: nobody leaves the general channel, and an account not in the
     * channel is `not_in_channel`.
     *
     * @param  string  $channel  The channel's id.
     * @param  array<array-key, mixed>  $data  The arguments.
     */
    private function kicked(string $channel, array $data): mixed
    {
        $user = $data['user'] ?? null;
        if ($channel === self::GENERAL) {
            return self::json(['ok' => false, 'error' => 'cant_kick_from_general']);
        }
        if (! in_array($user, $this->members[$channel], true)) {
            return self::json(['ok' => false, 'error' => 'not_in_channel']);
        }
        $this->members[$channel] = array_values(array_diff($this->members[$channel], [$user]));

        return self::json(['ok' => true, 'errors' => []]);
    }

    /**
     * The answer to conversations.setPurpose: the app must be in the channel, and the value as sent is at
     * most 250 characters; it is stored as sent and answered as the page's example answers it.
     *
     * @param  string  $channel  The channel's id.
     * @param  array<array-key, mixed>  $data  The arguments.
     */
    private function purposeSet(string $channel, array $data): mixed
    {
        $purpose = $data['purpose'] ?? null;
        if (! is_string($purpose)) {
            return self::json(['ok' => false, 'error' => 'invalid_arguments']);
        }
        if (! in_array(self::APP_ACCOUNT, $this->members[$channel], true)) {
            return self::json(['ok' => false, 'error' => 'not_in_channel']);
        }
        if (mb_strlen($purpose) > 250) {
            return self::json(['ok' => false, 'error' => 'too_long']);
        }
        $this->purposes[$channel] = $purpose;

        return self::json(['ok' => true, 'purpose' => $purpose]);
    }

    /**
     * A channel object, as conversations.list and its kin answer it.
     *
     * @param  string  $id  The channel's id.
     * @param  bool  $member  Whether the app is a member.
     * @return array<string, mixed>
     */
    private function channelObject(string $id, bool $member): array
    {
        $name = match ($id) {
            self::GENERAL => 'general',
            self::CHANNEL => 'workshop',
            self::OTHER_CHANNEL => 'outside',
            self::SHARED => 'partners',
            self::PRIVATE => 'admins',
            default => 'new-channel',
        };

        return [
            'id' => $id,
            'name' => $name,
            'is_channel' => ! str_starts_with($id, 'G'),
            'is_group' => str_starts_with($id, 'G'),
            'is_im' => false,
            'is_mpim' => false,
            'is_private' => str_starts_with($id, 'G'),
            'created' => 1800000000,
            'is_archived' => false,
            'is_general' => $id === self::GENERAL,
            'unlinked' => 0,
            'name_normalized' => $name,
            'is_shared' => $id === self::SHARED,
            'is_org_shared' => false,
            'is_pending_ext_shared' => false,
            'pending_shared' => [],
            'context_team_id' => 'T0123ABCDE',
            'updated' => 1800000000000,
            'parent_conversation' => null,
            'creator' => self::APP_ACCOUNT,
            'is_moved' => 0,
            'is_ext_shared' => $id === self::SHARED,
            'shared_team_ids' => ['T0123ABCDE'],
            'internal_team_ids' => [],
            'pending_connected_team_ids' => [],
            'is_member' => $member,
            'topic' => ['value' => '', 'creator' => '', 'last_set' => 0],
            'purpose' => isset($this->purposes[$id]) && $this->purposes[$id] !== '' ? ['value' => $this->purposes[$id], 'creator' => self::APP_ACCOUNT, 'last_set' => 1800000000] : ['value' => '', 'creator' => '', 'last_set' => 0],
            'properties' => [],
            'previous_names' => [],
            'num_members' => 1,
        ];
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
