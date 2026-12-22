<?php

declare(strict_types=1);

namespace Plugins\Slack;

use App\Contracts\Capabilities\ChatChannelMemberPage;
use App\Contracts\Capabilities\ChatChannelMembersAdded;
use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\Capabilities\MessageDestinationList;
use App\Contracts\Capabilities\MessageDestinationPage;
use App\Contracts\Capabilities\MessageDestinations;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ChatChannelMemberChange;
use App\Enums\Integrations\ChatChannelNotCreated;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;

/**
 * The members of the workspace's channels (docs/design.md SLK-1, SLK-4, D288), by the methods of Slack's
 * Web API that its reference documents: `conversations.list`, `.create`, `.join`, `.info`, `.members`,
 * `.invite` and `.kick`, with the bot scopes `channels:read`, `groups:read`, `channels:manage`,
 * `groups:write` and `channels:join`.
 *
 * Slack lets nobody remove a person from the workspace's general channel, so it is not listed, nor an
 * archived channel or one shared with another organization. A private channel is listed only when the
 * app is a member of it, since only then does Slack show it to the app. An addition is asked with
 * `force`, so the accounts Slack takes are added though another is refused, and each refused account is
 * named. Each of Slack's errors is answered as Slack's reference describes it: about the channel or the
 * account, it is not allowed there; about the app, its token or Slack itself, it is `unavailable`, so the
 * core changes nothing and asks again. Nothing here is pinned to one workspace: the token names it.
 *
 * The channels a post may go to are those the app sees (MSG-12): every public channel of the workspace and
 * each private channel the app has been invited to, listed by `conversations.list` with the scopes the app
 * already holds. Each keeps an announcement in its description, which Slack
 * holds to {@see PURPOSE_MOST} characters: read by `conversations.info` and written by
 * `conversations.setPurpose`, with the scopes the app already holds. The text is plain both ways: `&`,
 * `<` and `>` are escaped as Slack escapes a message's text, and unescaped when read. Slack posts a line
 * in the channel each time its description changes, which is accepted: the core writes only when the
 * text changes.
 */
final readonly class SlackChannels
{
    /** The most channels or members asked for in one page, the most Slack's reference recommends. */
    public const int PAGE = 200;

    /** The most pages of channels the channels a post may go to are read from: {@see MessageDestinations::MOST_LISTED} in all. */
    public const int LISTED_PAGES = MessageDestinations::MOST_LISTED / self::PAGE;

    /** The most characters of a channel's description: Slack's `too_long` is a description longer than 250 characters. */
    public const int PURPOSE_MOST = 250;

    /** Errors of conversations.info and .setPurpose that say Slack cannot be asked now, so the core asks again. */
    private const array PURPOSE_UNAVAILABLE = ['ratelimited', 'internal_error', 'fatal_error', 'service_unavailable', 'request_timeout'];

    /** Errors of conversations.info and .setPurpose that refuse the channel's description to the app, or the text. */
    private const array PURPOSE_NO_CHANNEL = ['not_in_channel', 'is_archived', 'channel_not_found', 'method_not_supported_for_channel_type', 'user_is_restricted', 'too_long', 'missing_scope', 'no_permission'];

    /** Errors of conversations.create that refuse the name or the app's creating a channel. */
    private const array CREATE_NOT_ALLOWED = ['invalid_name', 'invalid_name_maxlength', 'invalid_name_punctuation', 'invalid_name_required', 'invalid_name_specials', 'no_channel', 'cannot_create_channel', 'restricted_action'];

    /** Errors of conversations.join that refuse the channel to the app. */
    private const array JOIN_NOT_ALLOWED = ['channel_not_found', 'is_archived', 'app_cannot_join_channel', 'channel_is_limited_access', 'too_many_members', 'method_not_supported_for_channel_type'];

    /** Errors of conversations.members that say the channel is not one the app can read. */
    private const array MEMBERS_NO_CHANNEL = ['channel_not_found', 'method_not_supported_for_channel_type'];

    /** Errors of conversations.invite that refuse the channel, and so every account asked for. */
    private const array INVITE_CHANNEL_NOT_ALLOWED = ['channel_not_found', 'not_in_channel', 'is_archived', 'method_not_supported_for_channel_type', 'app_cannot_join_channel', 'restricted_action'];

    /** Errors of conversations.invite that refuse one account. */
    private const array INVITE_ACCOUNT_NOT_ALLOWED = ['cant_invite', 'cant_invite_self', 'user_not_found', 'user_is_restricted', 'ura_max_channels', 'no_permission', 'no_external_invite_permission', 'org_user_not_in_team', 'invitee_cant_see_channel'];

    /** Errors of conversations.kick that refuse the removal there. */
    private const array KICK_NOT_ALLOWED = ['cant_kick_from_general', 'cant_kick_self', 'restricted_action', 'channel_not_found', 'is_archived', 'method_not_supported_for_channel_type', 'no_permission', 'not_supported', 'user_not_found'];

    /**
     * @param  SlackApi  $api  Slack's Web API.
     */
    public function __construct(
        private SlackApi $api,
    ) {}

    /**
     * One page of the channels the app can keep: `conversations.list` of public and private channels,
     * archived ones left out by Slack, the general channel and those shared outside left out here.
     *
     * @param  SlackSettings  $settings  The plugin's settings, with the bot token.
     * @param  ?string  $cursor  Slack's `next_cursor` of the page before; null for the first page.
     * @return MessageDestinationPage|Refusal A refusal with code `invalidArgument` for a cursor Slack did not give;
     *                                        `unavailable` for settings that are not complete, or Slack refusing
     *                                        the token or failing.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    public function listChatChannels(SlackSettings $settings, ?string $cursor): MessageDestinationPage|Refusal
    {
        $response = $this->call($settings, 'read', 'conversations.list', ['types' => 'public_channel,private_channel', 'exclude_archived' => 'true', 'limit' => (string) self::PAGE, ...($cursor === null ? [] : ['cursor' => $cursor])]);
        if ($response instanceof Refusal) {
            return $response;
        }
        if ($response['ok'] !== true) {
            return self::cursorOrUnavailable($response, 'conversations.list');
        }
        $channels = $response['channels'] ?? null;
        if (! is_array($channels) || ! array_is_list($channels)) {
            return self::notAsDocumented('conversations.list');
        }
        $places = [];
        foreach ($channels as $channel) {
            $place = is_array($channel) ? self::place($channel) : null;
            if ($place === null) {
                return self::notAsDocumented('conversations.list');
            }
            if (($channel['is_general'] ?? false) !== true && ($channel['is_archived'] ?? false) !== true && ($channel['is_ext_shared'] ?? false) !== true) {
                $places[$place->id] = $place;
            }
        }

        return new MessageDestinationPage(array_values($places), self::nextCursor($response));
    }

    /**
     * Create a channel by `conversations.create`, of which the app is then a member and the manager.
     *
     * @param  SlackSettings  $settings  The plugin's settings, with the bot token.
     * @param  string  $name  Its name; Slack takes lowercase letters, numbers, hyphens and underscores, at most 80.
     * @param  bool  $private  Whether it is private.
     * @return MessageDestination|ChatChannelNotCreated|Refusal A refusal with code `unavailable` for settings that are
     *                                                          not complete, or Slack refusing the token or failing.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    public function createChatChannel(SlackSettings $settings, string $name, bool $private): MessageDestination|ChatChannelNotCreated|Refusal
    {
        $response = $this->call($settings, 'write', 'conversations.create', ['name' => $name, 'is_private' => $private]);
        if ($response instanceof Refusal) {
            return $response;
        }
        if ($response['ok'] !== true) {
            $error = SlackApi::errorOf($response);

            return match (true) {
                $error === 'name_taken' => ChatChannelNotCreated::NameTaken,
                in_array($error, self::CREATE_NOT_ALLOWED, true) => ChatChannelNotCreated::NotAllowed,
                default => self::unavailable("Slack did not create the channel ({$error})."),
            };
        }
        $channel = $response['channel'] ?? null;
        $place = is_array($channel) ? self::place($channel) : null;

        return $place ?? self::notAsDocumented('conversations.create');
    }

    /**
     * Make the app a member of a channel by `conversations.join`, which Slack's reference documents for a
     * public channel. A private channel is joined only by a member adding the app, so one the app is
     * already in is asked of `conversations.info`.
     *
     * @param  SlackSettings  $settings  The plugin's settings, with the bot token.
     * @param  string  $place  The channel's id.
     * @return ChatChannelMemberChange|Refusal A refusal with code `unavailable` for settings that are not
     *                                         complete, or Slack refusing the token or failing.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    public function joinChatChannel(SlackSettings $settings, string $place): ChatChannelMemberChange|Refusal
    {
        if (preg_match(SlackSettings::CHANNEL_ID, $place) !== 1) {
            return ChatChannelMemberChange::NotAllowed;
        }
        $response = $this->call($settings, 'write', 'conversations.join', ['channel' => $place]);
        if ($response instanceof Refusal) {
            return $response;
        }
        if ($response['ok'] === true) {
            return ChatChannelMemberChange::Done;
        }
        $error = SlackApi::errorOf($response);
        if ($error === 'method_not_supported_for_channel_type') {
            return $this->alreadyIn($settings, $place);
        }

        return in_array($error, self::JOIN_NOT_ALLOWED, true) ? ChatChannelMemberChange::NotAllowed : self::unavailable("Slack did not let the app join the channel ({$error}).");
    }

    /**
     * One page of a channel's members by `conversations.members`, the app's own account among them.
     *
     * @param  SlackSettings  $settings  The plugin's settings, with the bot token.
     * @param  string  $place  The channel's id.
     * @param  ?string  $cursor  Slack's `next_cursor` of the page before; null for the first page.
     * @return ChatChannelMemberPage|Refusal A refusal with code `channelUnsupported` for a channel Slack does not
     *                                       show the app; `invalidArgument` for a cursor Slack did not give;
     *                                       `unavailable` for settings that are not complete, or Slack refusing
     *                                       the token or failing.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    public function listMembers(SlackSettings $settings, string $place, ?string $cursor): ChatChannelMemberPage|Refusal
    {
        if (preg_match(SlackSettings::CHANNEL_ID, $place) !== 1) {
            return self::noChannel('The place is not a Slack channel\'s id.');
        }
        $response = $this->call($settings, 'read', 'conversations.members', ['channel' => $place, 'limit' => (string) self::PAGE, ...($cursor === null ? [] : ['cursor' => $cursor])]);
        if ($response instanceof Refusal) {
            return $response;
        }
        if ($response['ok'] !== true) {
            $error = SlackApi::errorOf($response);

            return in_array($error, self::MEMBERS_NO_CHANNEL, true) ? self::noChannel("Slack did not show the channel's members ({$error}).") : self::cursorOrUnavailable($response, 'conversations.members');
        }
        $members = $response['members'] ?? null;
        if (! is_array($members) || ! array_is_list($members)) {
            return self::notAsDocumented('conversations.members');
        }
        foreach ($members as $member) {
            if (! is_string($member) || preg_match(SlackEvent::ACCOUNT_ID, $member) !== 1) {
                return self::notAsDocumented('conversations.members');
            }
        }

        return new ChatChannelMemberPage(array_values(array_unique($members)), self::nextCursor($response));
    }

    /**
     * Add accounts to a channel by one `conversations.invite` with `force`, so Slack adds those it takes
     * and names each it refuses. An account already in the channel is added; one that is not an account's
     * id, or that Slack refuses there, is not allowed, and so is every account when Slack refuses the
     * channel itself, the app not being a member of it among the reasons. Slack sometimes refuses an
     * account without naming it, as it does a person who is not in the organization of an Enterprise
     * Grid workspace; then every account asked for is not allowed, since which one is not said.
     *
     * @param  SlackSettings  $settings  The plugin's settings, with the bot token.
     * @param  string  $place  The channel's id.
     * @param  list<string>  $accounts  The accounts' ids, each once, at most {@see ChatChannelMembersAdded::MOST}.
     * @return ChatChannelMembersAdded|Refusal A refusal with code `unavailable` for settings that are not complete,
     *                                         or Slack refusing the token or failing.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     * @throws \InvalidArgumentException When no account is given, more than the most, or one twice.
     */
    public function addMembers(SlackSettings $settings, string $place, array $accounts): ChatChannelMembersAdded|Refusal
    {
        if ($accounts === [] || count($accounts) > ChatChannelMembersAdded::MOST || count(array_unique($accounts)) !== count($accounts)) {
            throw new \InvalidArgumentException('An addition names 1 to '.ChatChannelMembersAdded::MOST.' accounts, each once.');
        }
        $ids = array_values(array_filter($accounts, static fn (string $account): bool => preg_match(SlackEvent::ACCOUNT_ID, $account) === 1));
        $notIds = array_values(array_diff($accounts, $ids));
        if ($ids === [] || preg_match(SlackSettings::CHANNEL_ID, $place) !== 1) {
            return new ChatChannelMembersAdded([], $accounts);
        }
        $response = $this->call($settings, 'write', 'conversations.invite', ['channel' => $place, 'users' => implode(',', $ids), 'force' => true]);
        if ($response instanceof Refusal) {
            return $response;
        }
        if ($response['ok'] === true) {
            return new ChatChannelMembersAdded($ids, $notIds);
        }
        $error = SlackApi::errorOf($response);
        $errors = $response['errors'] ?? null;
        if (! is_array($errors)) {
            return match (true) {
                $error === 'already_in_channel' => new ChatChannelMembersAdded($ids, $notIds),
                in_array($error, self::INVITE_CHANNEL_NOT_ALLOWED, true), in_array($error, self::INVITE_ACCOUNT_NOT_ALLOWED, true) => new ChatChannelMembersAdded([], $accounts),
                default => self::unavailable("Slack did not add the accounts to the channel ({$error})."),
            };
        }
        $refused = [];
        foreach ($errors as $each) {
            $account = is_array($each) ? ($each['user'] ?? null) : null;
            $why = is_array($each) ? SlackApi::errorOf($each) : '';
            if ($account === null && in_array($why, self::INVITE_ACCOUNT_NOT_ALLOWED, true)) {
                return new ChatChannelMembersAdded([], $accounts);
            }
            if (! is_string($account) || ! in_array($account, $ids, true)) {
                return self::notAsDocumented('conversations.invite');
            }
            if (in_array($why, self::INVITE_ACCOUNT_NOT_ALLOWED, true)) {
                $refused[$account] = true;
            } elseif ($why !== 'already_in_channel') {
                return self::unavailable("Slack did not add an account to the channel ({$why}).");
            }
        }
        $refused = array_keys($refused);

        return new ChatChannelMembersAdded(array_values(array_diff($ids, $refused)), [...$notIds, ...$refused]);
    }

    /**
     * Remove one account from a channel by `conversations.kick`. An account not in the channel is done.
     *
     * @param  SlackSettings  $settings  The plugin's settings, with the bot token.
     * @param  string  $place  The channel's id.
     * @param  string  $account  The account's id.
     * @return ChatChannelMemberChange|Refusal A refusal with code `unavailable` for settings that are not
     *                                         complete, or Slack refusing the token or failing.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    public function removeMember(SlackSettings $settings, string $place, string $account): ChatChannelMemberChange|Refusal
    {
        if (preg_match(SlackSettings::CHANNEL_ID, $place) !== 1 || preg_match(SlackEvent::ACCOUNT_ID, $account) !== 1) {
            return ChatChannelMemberChange::NotAllowed;
        }
        $response = $this->call($settings, 'write', 'conversations.kick', ['channel' => $place, 'user' => $account]);
        if ($response instanceof Refusal) {
            return $response;
        }
        if ($response['ok'] === true) {
            return ChatChannelMemberChange::Done;
        }
        $error = SlackApi::errorOf($response);

        return match (true) {
            $error === 'not_in_channel' => ChatChannelMemberChange::Done,
            in_array($error, self::KICK_NOT_ALLOWED, true) => ChatChannelMemberChange::NotAllowed,
            default => self::unavailable("Slack did not remove the account from the channel ({$error})."),
        };
    }

    /**
     * The channels a post may go to: those the app sees, by `conversations.list` of public and private
     * channels with archived ones left out, page after page of {@see PAGE}, at most {@see LISTED_PAGES} pages,
     * so at most {@see MessageDestinations::MOST_LISTED} channels. Each keeps an announcement in its
     * description of at most {@see PURPOSE_MOST} characters. The whole listing takes at most the seconds one
     * call to the plugin may take: each request is given no more than is left of them, and none is made once
     * they have run out.
     *
     * @param  SlackSettings  $settings  The plugin's settings, with the bot token.
     * @param  ClockInterface  $clock  The time the listing is held to.
     * @param  int  $seconds  The seconds the whole listing may take.
     * @return MessageDestinationList|Refusal The channels, and whether Slack holds more after the last page read;
     *                                        a refusal with code `unavailable` for settings that are not complete,
     *                                        or Slack refusing the token or failing.
     *
     * @throws PluginTimedOut When Slack cannot be reached, or the listing is not done, in time.
     */
    public function listDestinations(SlackSettings $settings, ClockInterface $clock, int $seconds): MessageDestinationList|Refusal
    {
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $deadline = self::seconds($clock) + $seconds;
        $places = [];
        $cursor = null;
        for ($page = 0; $page < self::LISTED_PAGES; $page++) {
            $left = $deadline - self::seconds($clock);
            if ($left <= 0) {
                throw new PluginTimedOut('Slack did not list the channels in the time one call may take.');
            }
            $response = $this->api->read('conversations.list', ['types' => 'public_channel,private_channel', 'exclude_archived' => 'true', 'limit' => (string) self::PAGE, ...($cursor === null ? [] : ['cursor' => $cursor])], (string) $settings->botToken, $left);
            if ($response instanceof Refusal) {
                return $response;
            }
            if ($response['ok'] !== true) {
                return self::unavailable('Slack did not list the channels ('.SlackApi::errorOf($response).').');
            }
            $channels = $response['channels'] ?? null;
            if (! is_array($channels) || ! array_is_list($channels)) {
                return self::notAsDocumented('conversations.list');
            }
            foreach ($channels as $channel) {
                $place = is_array($channel) ? self::place($channel, self::PURPOSE_MOST) : null;
                if ($place === null) {
                    return self::notAsDocumented('conversations.list');
                }
                $places[$place->id] ??= $place;
            }
            $cursor = self::nextCursor($response);
            if ($cursor === null) {
                break;
            }
        }

        return new MessageDestinationList(array_slice(array_values($places), 0, MessageDestinations::MOST_LISTED), $cursor !== null || count($places) > MessageDestinations::MOST_LISTED);
    }

    /**
     * The text a channel's description holds, by `conversations.info`, unescaped, so it is what a person
     * reads. A place that is not a channel's id is refused with no call.
     *
     * @param  SlackSettings  $settings  The plugin's settings, with the bot token.
     * @param  string  $place  The channel's id.
     * @return string|Refusal The text; the empty string where the description is unset. A refusal with code
     *                        `channelUnsupported` for a place that is not a channel's id or a channel Slack
     *                        refuses to the app; `unavailable` for settings that are not complete, or Slack over its
     *                        limit, refusing the token or failing.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    public function readPurpose(SlackSettings $settings, string $place): string|Refusal
    {
        if (preg_match(SlackSettings::CHANNEL_ID, $place) !== 1) {
            return self::noChannel('The place is not a Slack channel\'s id.');
        }

        return $this->purposeOf($settings, $place);
    }

    /**
     * Write a text as a channel's description by `conversations.setPurpose`, escaped as Slack escapes a
     * message's text, then read it back by `conversations.info`, so the answer and every later read come
     * from the same call. What setPurpose answers of the description is not read. A place that is not a
     * channel's id is refused with no call. Slack posts a line in the channel at each change, which is
     * accepted: the core writes only when the text changes.
     *
     * @param  SlackSettings  $settings  The plugin's settings, with the bot token.
     * @param  string  $place  The channel's id.
     * @param  string  $text  The whole text, as a person reads it.
     * @return string|Refusal The text as `conversations.info` then answers it, unescaped. A refusal with code
     *                        `channelUnsupported` for a place that is not a channel's id or a channel Slack
     *                        refuses to the app, or a text Slack does not take; `unavailable` for settings that are not
     *                        complete, or Slack over its limit, refusing the token or failing.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    public function writePurpose(SlackSettings $settings, string $place, string $text): string|Refusal
    {
        if (preg_match(SlackSettings::CHANNEL_ID, $place) !== 1) {
            return self::noChannel('The place is not a Slack channel\'s id.');
        }
        $response = $this->call($settings, 'write', 'conversations.setPurpose', ['channel' => $place, 'purpose' => str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text)]);
        if ($response instanceof Refusal) {
            return $response;
        }
        if ($response['ok'] !== true) {
            return self::purposeRefusal($response, 'conversations.setPurpose');
        }

        return $this->purposeOf($settings, $place);
    }

    /**
     * A channel's description as `conversations.info` answers it, unescaped.
     *
     * @param  SlackSettings  $settings  The plugin's settings, with the bot token.
     * @param  string  $place  The channel's id.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    private function purposeOf(SlackSettings $settings, string $place): string|Refusal
    {
        $response = $this->call($settings, 'read', 'conversations.info', ['channel' => $place]);
        if ($response instanceof Refusal) {
            return $response;
        }
        if ($response['ok'] !== true) {
            return self::purposeRefusal($response, 'conversations.info');
        }
        $channel = $response['channel'] ?? null;
        $purpose = is_array($channel) ? ($channel['purpose'] ?? null) : null;
        $value = is_array($purpose) ? ($purpose['value'] ?? null) : null;
        if (! is_string($value)) {
            return self::notAsDocumented('conversations.info');
        }

        return str_replace(['&lt;', '&gt;', '&amp;'], ['<', '>', '&'], $value);
    }

    /**
     * The refusal of an error of a method about a channel's description: Slack over its limit or failing is
     * `unavailable`; about the channel, the app's place in it or the text, it is `channelUnsupported`; any
     * other, about the app or its token, is `unavailable`.
     *
     * @param  array<array-key, mixed>  $response  The answer's body.
     * @param  string  $method  The method.
     */
    private static function purposeRefusal(array $response, string $method): Refusal
    {
        $error = SlackApi::errorOf($response);

        return match (true) {
            in_array($error, self::PURPOSE_UNAVAILABLE, true) => self::unavailable("Slack cannot be asked about the channel's description now ({$method}: {$error})."),
            in_array($error, self::PURPOSE_NO_CHANNEL, true) => self::noChannel("Slack's {$method} refused the channel's description ({$error})."),
            default => self::unavailable("Slack did not answer {$method} ({$error})."),
        };
    }

    /**
     * The moment a clock shows, in seconds with their fraction.
     *
     * @param  ClockInterface  $clock  The clock.
     */
    private static function seconds(ClockInterface $clock): float
    {
        return (float) $clock->now()->format('U.u');
    }

    /**
     * Whether the app is already a member of a channel it cannot join, by `conversations.info`.
     *
     * @param  SlackSettings  $settings  The plugin's settings, with the bot token.
     * @param  string  $place  The channel's id.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    private function alreadyIn(SlackSettings $settings, string $place): ChatChannelMemberChange|Refusal
    {
        $response = $this->call($settings, 'read', 'conversations.info', ['channel' => $place]);
        if ($response instanceof Refusal) {
            return $response;
        }
        if ($response['ok'] !== true) {
            $error = SlackApi::errorOf($response);

            return $error === 'channel_not_found' ? ChatChannelMemberChange::NotAllowed : self::unavailable("Slack did not show the channel ({$error}).");
        }
        $channel = $response['channel'] ?? null;

        return is_array($channel) && ($channel['is_member'] ?? false) === true ? ChatChannelMemberChange::Done : ChatChannelMemberChange::NotAllowed;
    }

    /**
     * Call a method with the bot token of the settings.
     *
     * @param  SlackSettings  $settings  The plugin's settings, with the bot token.
     * @param  'read'|'write'  $how  Whether its arguments go as a form, for a method that reads, or as JSON.
     * @param  string  $method  The method's name.
     * @param  array<string, string|bool>  $arguments  Its arguments.
     * @return array<array-key, mixed>|Refusal The answer's body; a refusal with code `unavailable`.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    private function call(SlackSettings $settings, string $how, string $method, array $arguments): array|Refusal
    {
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }

        return $how === 'read'
            ? $this->api->read($method, array_map(static fn (string|bool $value): string => is_bool($value) ? ($value ? 'true' : 'false') : $value, $arguments), (string) $settings->botToken)
            : $this->api->write($method, $arguments, (string) $settings->botToken);
    }

    /**
     * A channel object of Slack's as a place, or null when it is not one.
     *
     * @param  array<array-key, mixed>  $channel  The object.
     * @param  ?int  $descriptionMaxLength  The most characters of its description, where a post may go there; null elsewhere.
     */
    private static function place(array $channel, ?int $descriptionMaxLength = null): ?MessageDestination
    {
        $id = $channel['id'] ?? null;
        $name = $channel['name'] ?? null;
        $private = $channel['is_private'] ?? null;
        if (! is_string($id) || preg_match(SlackSettings::CHANNEL_ID, $id) !== 1 || ! is_string($name) || ! is_bool($private)) {
            return null;
        }
        try {
            return new MessageDestination($id, $name, $private, $descriptionMaxLength);
        } catch (PluginNonsense) {
            return null;
        }
    }

    /**
     * Slack's cursor of the next page, or null on the last, where Slack gives an empty one.
     *
     * @param  array<array-key, mixed>  $response  The answer's body.
     */
    private static function nextCursor(array $response): ?string
    {
        $metadata = $response['response_metadata'] ?? null;
        $cursor = is_array($metadata) ? ($metadata['next_cursor'] ?? null) : null;

        return is_string($cursor) && $cursor !== '' && MessageDestination::isCursor($cursor) ? $cursor : null;
    }

    /**
     * The refusal of a page whose cursor Slack did not give, or of anything else as unavailable.
     *
     * @param  array<array-key, mixed>  $response  The answer's body.
     * @param  string  $method  The method.
     */
    private static function cursorOrUnavailable(array $response, string $method): Refusal
    {
        $error = SlackApi::errorOf($response);

        return $error === 'invalid_cursor'
            ? new Refusal(RefusalCode::InvalidArgument, 'The page asked for is not one Slack gave.', "Slack's {$method} refused the cursor.")
            : self::unavailable("Slack did not answer {$method} ({$error}).");
    }

    /**
     * A refusal for a channel the app cannot read.
     *
     * @param  string  $why  Why, for the developer.
     */
    private static function noChannel(string $why): Refusal
    {
        return new Refusal(RefusalCode::ChannelUnsupported, 'Slack does not show this channel to the app.', $why);
    }

    /**
     * A refusal of Slack's that is not about the channel or the account.
     *
     * @param  string  $message  What happened, for an admin.
     */
    private static function unavailable(string $message): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $message, 'The outside system refused the call for a reason that is not about the channel or the account.');
    }

    /**
     * A refusal of an answer that is not what Slack's reference gives.
     *
     * @param  string  $method  The method.
     */
    private static function notAsDocumented(string $method): Refusal
    {
        return self::unavailable("Slack's answer to {$method} is not what its documentation gives.");
    }
}
