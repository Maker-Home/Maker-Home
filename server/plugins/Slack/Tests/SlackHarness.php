<?php

declare(strict_types=1);

namespace Plugins\Slack\Tests;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Integrations\MemoryPluginCache;
use Plugins\Slack\EventProof;
use Plugins\Slack\KeptEvent;
use Plugins\Slack\SlackApi;
use Plugins\Slack\SlackChannels;
use Plugins\Slack\SlackTransport;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\RecordingMessageReplies;
use Tests\Support\Integrations\StoppedClock;
use Tests\Support\MemoryLogger;

/**
 * The Slack plugin as a test drives it: made as the registry makes it, with complete settings unless a
 * test changes them, its store in memory and Slack's Web API recorded; and calls signed as Slack signs
 * them.
 */
final class SlackHarness
{
    /** The signing secret, which a test looks for where it must not be. */
    public const string SIGNING_SECRET = '8f742231b10e8888abcd99edabcd85a5';

    /** Slack's Web API, recorded. */
    public readonly RecordedSlack $slack;

    /** The plugin's own store. */
    public readonly MemoryPluginStore $store;

    /** The log. */
    public readonly MemoryLogger $log;

    /** The core's handler of replies, which keeps what it is handed. */
    public readonly RecordingMessageReplies $replies;

    /** The plugin's own memory, which lasts across the plugins this harness makes, as the registry's does. */
    public readonly MemoryPluginCache $cache;

    /** The clock the plugin is given in place of one stopped at the moment a test names; null for that one. */
    public ?ClockInterface $clock = null;

    /** The seconds one call to the plugin may take. */
    public int $callSeconds = IntegrationSettings::DEFAULT_CALL_SECONDS;

    /**
     * Everything the plugin is given, fresh.
     */
    public function __construct()
    {
        $this->slack = new RecordedSlack;
        $this->store = new MemoryPluginStore;
        $this->log = new MemoryLogger;
        $this->replies = new RecordingMessageReplies;
        $this->cache = new MemoryPluginCache;
    }

    /**
     * Complete settings, as an admin saves them.
     *
     * @return array<string, string>
     */
    public static function settings(): array
    {
        return [
            'botToken' => RecordedSlack::TOKEN,
            'signingSecret' => self::SIGNING_SECRET,
            'channels' => RecordedSlack::CHANNEL.', '.RecordedSlack::OTHER_CHANNEL,
        ];
    }

    /**
     * The plugin, with the settings changed as given: a null value is a setting left unset.
     *
     * @param  array<string, ?string>  $changes  The settings to change.
     * @param  \DateTimeImmutable  $now  The time its clock shows.
     */
    public function transport(array $changes = [], \DateTimeImmutable $now = new \DateTimeImmutable('@1800000000')): SlackTransport
    {
        $settings = array_filter([...self::settings(), ...$changes], static fn (?string $value): bool => $value !== null);

        $context = new PluginContext('Slack', new PluginSettings($settings), $this->store, $this->cache, $this->callSeconds);
        $api = new SlackApi($this->slack->http);

        return new SlackTransport(
            $context,
            $api,
            new EventProof,
            new SlackChannels($api),
            $this->clock ?? new StoppedClock($now),
            $this->log,
            $this->replies,
        );
    }

    /**
     * An event Slack posts about an account, as its Events API documents the outer call.
     *
     * @param  string  $eventType  The event's type.
     * @param  string|array<string, mixed>  $user  The account's id, or the user object the event carries.
     * @param  string  $eventId  The call's id.
     * @param  \DateTimeImmutable  $at  When Slack sent it.
     * @return string The body, as it is posted.
     */
    public static function event(string $eventType, string|array $user, string $eventId, \DateTimeImmutable $at): string
    {
        return (string) json_encode([
            'token' => 'Jhj5dZrVaK7ZwHHjRyZWjbDl',
            'team_id' => 'T0123ABCDE',
            'api_app_id' => 'A0123ABCDE',
            'event' => ['type' => $eventType, 'user' => $user, 'event_ts' => $at->format('U').'.000200'],
            'type' => 'event_callback',
            'authorizations' => [['enterprise_id' => null, 'team_id' => 'T0123ABCDE', 'user_id' => 'U0999NOTICE', 'is_bot' => true, 'is_enterprise_install' => false]],
            'event_id' => $eventId,
            'event_time' => (int) $at->format('U'),
            'event_context' => '4-eyJldCI6InRlYW1fam9pbiJ9',
        ], JSON_UNESCAPED_SLASHES);
    }

    /**
     * A message a person typed in the app's direct messages, as the Events API posts `message.im`: in the
     * thread under one of the app's messages where a `thread_ts` is given, else on its own.
     *
     * @param  string  $user  The account that typed it.
     * @param  string  $text  What they typed.
     * @param  ?string  $threadTs  The `ts` of the message it is typed under; null for none.
     * @param  string  $eventId  The call's id.
     * @param  \DateTimeImmutable  $at  When Slack sent it.
     * @param  array<string, mixed>  $more  More of the event, such as `bot_id`, `subtype` or `files`.
     * @return string The body, as it is posted.
     */
    public static function directMessage(string $user, string $text, ?string $threadTs, string $eventId, \DateTimeImmutable $at, array $more = []): string
    {
        $ts = $at->format('U').'.000300';

        return (string) json_encode([
            'token' => 'Jhj5dZrVaK7ZwHHjRyZWjbDl',
            'team_id' => 'T0123ABCDE',
            'api_app_id' => 'A0123ABCDE',
            'event' => [
                'type' => 'message',
                'channel' => RecordedSlack::DIRECT,
                'user' => $user,
                'text' => $text,
                'ts' => $ts,
                ...($threadTs === null ? [] : ['thread_ts' => $threadTs]),
                'event_ts' => $ts,
                'channel_type' => 'im',
                ...$more,
            ],
            'type' => 'event_callback',
            'event_id' => $eventId,
            'event_time' => (int) $at->format('U'),
        ], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Slack's check of the app's address.
     *
     * @param  string  $challenge  The challenge it carries.
     * @return string The body, as it is posted.
     */
    public static function urlVerification(string $challenge): string
    {
        return (string) json_encode(['token' => 'Jhj5dZrVaK7ZwHHjRyZWjbDl', 'challenge' => $challenge, 'type' => 'url_verification']);
    }

    /**
     * A call as it arrives at the door, with the headers Slack sends, signed as Slack signs it.
     *
     * @param  string  $body  The body.
     * @param  \DateTimeImmutable  $sentAt  When Slack sent it, which its timestamp says.
     * @param  \DateTimeImmutable  $arrivedAt  When it arrives.
     * @param  ?string  $secret  The secret it is signed with; the app's when null.
     */
    public static function call(string $body, \DateTimeImmutable $sentAt, \DateTimeImmutable $arrivedAt, ?string $secret = null): IncomingWebhook
    {
        $timestamp = $sentAt->format('U');

        return new IncomingWebhook($body, 'application/json', [
            'x-slack-request-timestamp' => $timestamp,
            'x-slack-signature' => EventProof::signature($secret ?? self::SIGNING_SECRET, $timestamp, $body),
            'user-agent' => 'Slackbot 1.0 (+https://api.slack.com/robots)',
        ], $arrivedAt);
    }

    /**
     * A call as it is stored: what is kept of its body, its type, and no headers.
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     */
    public static function stored(IncomingWebhook $call): IncomingWebhook
    {
        return new IncomingWebhook(KeptEvent::of($call), $call->contentType, [], $call->receivedAt);
    }
}
