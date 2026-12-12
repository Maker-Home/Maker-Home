<?php

declare(strict_types=1);

namespace Plugins\Slack;

use App\Contracts\Capabilities\ChatChannelDescription;
use App\Contracts\Capabilities\ChatChannelMemberPage;
use App\Contracts\Capabilities\ChatChannelMembersAdded;
use App\Contracts\Capabilities\ChatChannelMembership;
use App\Contracts\Capabilities\IncomingReply;
use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\Capabilities\MessageDestinationPage;
use App\Contracts\Capabilities\MessageDestinations;
use App\Contracts\Capabilities\MessageReplies;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\ReplyReceived;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SentMessage;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ChatChannelMemberChange;
use App\Enums\Integrations\ChatChannelNotCreated;
use App\Enums\Integrations\MessageChannel;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Chat through one Slack workspace (docs/design.md MSG-1, SLK-1, SLK-2, SLK-7, SLK-11): the second
 * message transport, and the receiver of the events Slack posts to the app.
 *
 * It carries chat to one person, as a direct message from the app to their account (the account's id is
 * the address, as the core links it), and to a destination, as a post to a channel that its settings
 * name and to no other. Both go by `chat.postMessage` through {@see SlackApi}. The core hands it plain
 * text (R82), so every character is to show as written. Slack reads a message's `text` as its markup
 * even when told not to (`mrkdwn` off still draws a `*` as bold), so what is shown is one block of rich
 * text holding the text as written, which Slack draws with no formatting and no mention. A word that is
 * a whole `https://` address is a link element showing the address itself, so it opens and every
 * character still shows as written (SLK-8); an address typed in Slack's own form, `<address|label>`, is
 * text like any other. The
 * `text` is kept as the words a notification shows, escaped as Slack documents so that nothing in it is
 * read as a mention of everyone, a channel or a link, and no preview is unfurled. It keeps no answer of its own: the core records what each post answered, and never hands one
 * message over twice (R101); Slack takes no idempotency key. An account or a channel Slack refuses is
 * `channelUnsupported`, so the
 * core tries the next channel; Slack over its limit, refusing the token or failing is `unavailable`, so
 * the message waits and is tried again (SLK-11); Slack out of reach is a time-out fault.
 *
 * It finds the account of a person by their email address ({@see findAccountByEmail()}), for the core to tie as
 * a match (D149), as it declares. It keeps the members of the workspace's channels ({@see SlackChannels}),
 * as it declares too (SLK-4, D288). The channels a post may go to are those its settings name, as Slack
 * names them ({@see listDestinations()}, MSG-12), and it keeps an announcement in each one's description,
 * which Slack holds to 250 characters ({@see getDescription()}, {@see setDescription()}); Slack
 * posts a line in the channel each time a description changes, which is accepted, since the core writes
 * only when the text changes. Calls are proven at the door ({@see EventProof}); the address check,
 * once proven, is answered with its challenge as plain text, which the door sends back (Slack saves the
 * address only when it is answered so), as it declares too. Word that the app was removed or its token revoked
 * is warned of.
 *
 * It receives replies (EVT-46), as it declares: a message a person sends in the app's direct messages,
 * `message.im`, is handed to the core's handler of replies ({@see MessageReplies}). A reply typed in the thread
 * under the app's message carries that message's `ts` as its `thread_ts`, so it names the message by
 * `{channel}:{thread_ts}`, the outside id {@see send()} answered for it; one typed outside a thread names
 * none. Its text is made plain as Slack's page on formatting documents it ({@see SlackText}). Slack threads replies itself, so the reply token a message carries is not used. A message a bot sent,
 * the app's own among them (it carries `bot_id`), an edit, a deletion and any other subtype is not a reply and
 * is ignored, so the thread keeps what was first said; a file shared is counted and not handed in. Where the
 * core does not place a reply and gives words to say, they are posted back where it was typed. Slack sends an
 * event again when it is not answered in three seconds; the door answers at once and stops a second arrival by
 * its `event_id` (to confirm: whether a retry keeps its `event_id`, and that the app's own posts arrive with
 * `bot_id`). Neither a message's text nor a call's body is ever logged, and no refusal or fault carries a
 * secret.
 */
final readonly class SlackTransport implements ChatChannelDescription, ChatChannelMembership, MessageDestinations, MessageTransportInterface, WebhookReceiver
{
    /** Slack's errors of chat.postMessage that refuse the recipient or the message, as against the app or the call. */
    private const array REFUSES_RECIPIENT = ['channel_not_found', 'not_in_channel', 'is_archived', 'user_not_found', 'user_disabled', 'cannot_dm_bot', 'restricted_action', 'msg_too_long', 'msg_blocks_too_long', 'invalid_blocks', 'no_text'];

    /** How long what Slack answered of the channels a post may go to is kept, in seconds. */
    public const int POST_DESTINATIONS_SECONDS = 60;

    /** The start of the key in the plugin's memory of the channels a post may go to; a digest of the channels set follows it. */
    private const string DESTINATIONS_KEY = 'postPlaces:';

    /** The event of a message in a conversation the app is in, its direct messages among them. */
    private const string MESSAGE = 'message';

    /** What the id of a direct message's conversation looks like. */
    private const string DIRECT_CHANNEL = '/^D[A-Z0-9]{8,20}$/';

    /** The events that say the app's token no longer works. */
    private const array TOKEN_GONE = ['app_uninstalled', 'tokens_revoked'];

    /**
     * @param  PluginContext  $context  Its settings and its own store.
     * @param  SlackApi  $api  Slack's Web API.
     * @param  EventProof  $proof  Proves a call.
     * @param  SlackChannels  $channels  The members of the workspace's channels.
     * @param  ClockInterface  $clock  When a message is taken.
     * @param  LoggerInterface  $log  The log.
     * @param  MessageReplies  $replies  The core's taker of the replies people send in the app's direct messages.
     */
    public function __construct(
        private PluginContext $context,
        private SlackApi $api,
        private EventProof $proof,
        private SlackChannels $channels,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private MessageReplies $replies,
    ) {}

    /**
     * Ask Slack whom the token belongs to, which proves it and changes nothing, and say which workspace it
     * is and what of the settings is not yet right.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        $settings = SlackSettings::read($this->context->settings);
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return new SelfTestOutcome(false, $refused->message);
        }
        $result = $this->api->read('auth.test', [], (string) $settings->botToken);
        if ($result instanceof Refusal) {
            return new SelfTestOutcome(false, $result->message);
        }
        if ($result['ok'] !== true) {
            return new SelfTestOutcome(false, 'Slack refused the token ('.SlackApi::errorOf($result).'). Check the bot token and that the app is installed in the workspace.');
        }
        $team = is_string($result['team'] ?? null) ? mb_substr(preg_replace('/[^\pL\pN .,&\'-]/u', '', $result['team']) ?? '', 0, 100) : '';
        $detail = 'Slack took the token, for the workspace '.($team === '' ? 'it names' : $team).'. '
            .sprintf('%d channel(s) are set for posts.', count($settings->channels));
        if (! $settings->channelsReadable) {
            $detail .= ' A channel set is not a channel\'s id, such as C0123456789, and is not posted to.';
        }
        $events = $settings->eventRefusal();

        return new SelfTestOutcome(true, $detail.($events === null ? '' : ' Events cannot be heard yet: '.$events));
    }

    /**
     * Post one message, to a person's account or to a channel the settings name.
     *
     * @param  OutgoingMessage  $message  The message.
     * @return SentMessage|Refusal A refusal with code `channelUnsupported` for another channel, an address
     *                             that is not an account's id, a channel the settings do not name, or an
     *                             account or a channel Slack refuses; `unavailable` for settings that are
     *                             not complete, or Slack over its limit, refusing the token or failing.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    #[\Override]
    public function send(OutgoingMessage $message): SentMessage|Refusal
    {
        if ($message->channel !== MessageChannel::Chat) {
            return self::channelUnsupported('This transport carries chat.');
        }
        $settings = SlackSettings::read($this->context->settings);
        $to = $message->to->destination ?? (string) $message->to->address;
        if ($message->to->isDestination() ? ! $settings->allows($to) : preg_match(SlackEvent::ACCOUNT_ID, $to) !== 1) {
            return self::channelUnsupported($message->to->isDestination() ? 'The channel is not one the plugin\'s settings name.' : 'The recipient\'s address is not the id of a Slack account.');
        }
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $result = $this->api->write('chat.postMessage', [
            'channel' => $to,
            'text' => self::text($message),
            'blocks' => self::blocks($message),
            'unfurl_links' => false,
            'unfurl_media' => false,
        ], (string) $settings->botToken);
        if ($result instanceof Refusal) {
            return $result;
        }
        if ($result['ok'] !== true) {
            $error = SlackApi::errorOf($result);

            return in_array($error, self::REFUSES_RECIPIENT, true)
                ? self::channelUnsupported("Slack refused the message ({$error}).")
                : new Refusal(RefusalCode::Unavailable, "Slack did not take the message ({$error}).", 'The outside system refused the call for a reason that is not about the message.');
        }
        $channel = $result['channel'] ?? null;
        $ts = $result['ts'] ?? null;
        if (! is_string($channel) || ! is_string($ts) || preg_match('/^\d+\.\d+$/', $ts) !== 1) {
            return new Refusal(RefusalCode::Unavailable, 'Slack\'s answer to chat.postMessage is not what its documentation gives.', 'The outside system did not name the message it took.');
        }

        return new SentMessage($channel.':'.$ts, $this->clock->now());
    }

    /**
     * Find the Slack account of a person by their email address (SLK-2, D149), for the core to tie as a
     * match: `users.lookupByEmail`, as Slack documents it. A deactivated account and an app's own account
     * are no person's.
     *
     * @param  string  $email  The person's email address.
     * @return string|Refusal|null The account's id; null when no account in the workspace has the address;
     *                             a refusal with code `unavailable` for settings that are not complete, or
     *                             Slack refusing the token or failing.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    #[\Override]
    public function findAccountByEmail(string $email): string|Refusal|null
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        $settings = SlackSettings::read($this->context->settings);
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $result = $this->api->read('users.lookupByEmail', ['email' => $email], (string) $settings->botToken);
        if ($result instanceof Refusal) {
            return $result;
        }
        if ($result['ok'] !== true) {
            $error = SlackApi::errorOf($result);

            return $error === 'users_not_found' ? null : new Refusal(RefusalCode::Unavailable, "Slack did not look the address up ({$error}).", 'The outside system refused the call for a reason that is not about the address.');
        }
        $user = $result['user'] ?? null;
        $id = is_array($user) ? ($user['id'] ?? null) : null;
        if (! is_string($id) || preg_match(SlackEvent::ACCOUNT_ID, $id) !== 1) {
            return new Refusal(RefusalCode::Unavailable, 'Slack\'s answer to users.lookupByEmail is not what its documentation gives.', 'The outside system did not name the account it found.');
        }

        return ($user['deleted'] ?? false) === true || ($user['is_bot'] ?? false) === true ? null : $id;
    }

    /**
     * The channels a post may go to ({@see SlackChannels::listDestinations()}): those its settings name that
     * Slack knows, each by Slack's name for it, asked of Slack within the seconds one call may take. What
     * Slack answered is kept in the plugin's own memory for {@see POST_DESTINATIONS_SECONDS}, under the channels
     * set, so a form drawn again soon does not ask Slack again and a changed setting is asked at once; a
     * refusal or a failure is not kept. The ids Slack does not know are left out and logged, in one line
     * each time Slack is asked. Each channel carries the most characters of its description.
     *
     * @return list<MessageDestination>|Refusal A refusal with code `unavailable` for settings that are not
     *                                          complete, or Slack refusing the token or failing.
     *
     * @throws PluginTimedOut When Slack cannot be reached, or does not name the channels, in time.
     */
    #[\Override]
    public function listDestinations(): array|Refusal
    {
        $settings = SlackSettings::read($this->context->settings);
        $key = self::DESTINATIONS_KEY.hash('sha256', implode(',', $settings->channels));
        $kept = self::readKeptDestinations($this->context->cache->get($key));
        if ($kept !== null) {
            return $kept;
        }
        $found = $this->channels->listDestinations($settings, $this->clock, $this->context->callSeconds);
        if ($found instanceof Refusal) {
            return $found;
        }
        if ($found['unknown'] !== []) {
            $this->log->warning('A channel the Slack settings name is not one Slack knows, so a post cannot go there', ['plugin' => $this->context->name, 'channels' => $found['unknown']]);
        }
        $this->context->cache->put($key, (string) json_encode(array_map(static fn (MessageDestination $place): array => [$place->id, $place->name, $place->private, $place->descriptionMaxLength], $found['places'])), self::POST_DESTINATIONS_SECONDS);

        return $found['places'];
    }

    /**
     * The text a channel's description holds ({@see SlackChannels::readPurpose()}).
     *
     * @param  string  $channelId  The chat channel's id.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    #[\Override]
    public function getDescription(string $channelId): string|Refusal
    {
        return $this->channels->readPurpose(SlackSettings::read($this->context->settings), $channelId);
    }

    /**
     * Write a text as a channel's description ({@see SlackChannels::writePurpose()}).
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  string  $text  The whole text.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    #[\Override]
    public function setDescription(string $channelId, string $text): string|Refusal
    {
        return $this->channels->writePurpose(SlackSettings::read($this->context->settings), $channelId, $text);
    }

    /**
     * One page of the channels it can keep ({@see SlackChannels::listChatChannels()}).
     *
     * @param  ?string  $cursor  The cursor of the page before; null for the first page.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    #[\Override]
    public function listChatChannels(?string $cursor): MessageDestinationPage|Refusal
    {
        return $this->channels->listChatChannels(SlackSettings::read($this->context->settings), $cursor);
    }

    /**
     * Create a channel ({@see SlackChannels::createChatChannel()}).
     *
     * @param  string  $name  Its name.
     * @param  bool  $private  Whether it is private.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    #[\Override]
    public function createChatChannel(string $name, bool $private): MessageDestination|ChatChannelNotCreated|Refusal
    {
        return $this->channels->createChatChannel(SlackSettings::read($this->context->settings), $name, $private);
    }

    /**
     * Make the app a member of a channel ({@see SlackChannels::joinChatChannel()}).
     *
     * @param  string  $channelId  The chat channel's id.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    #[\Override]
    public function joinChatChannel(string $channelId): ChatChannelMemberChange|Refusal
    {
        return $this->channels->joinChatChannel(SlackSettings::read($this->context->settings), $channelId);
    }

    /**
     * One page of a channel's members ({@see SlackChannels::listMembers()}).
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  ?string  $cursor  The cursor of the page before; null for the first page.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    #[\Override]
    public function listMembers(string $channelId, ?string $cursor): ChatChannelMemberPage|Refusal
    {
        return $this->channels->listMembers(SlackSettings::read($this->context->settings), $channelId, $cursor);
    }

    /**
     * Add accounts to a channel ({@see SlackChannels::addMembers()}).
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  list<string>  $accounts  The accounts' ids, each once.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     * @throws \InvalidArgumentException When no account is given, more than the most, or one twice.
     */
    #[\Override]
    public function addMembers(string $channelId, array $accounts): ChatChannelMembersAdded|Refusal
    {
        return $this->channels->addMembers(SlackSettings::read($this->context->settings), $channelId, $accounts);
    }

    /**
     * Remove one account from a channel ({@see SlackChannels::removeMember()}).
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  string  $account  The account's id.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    #[\Override]
    public function removeMember(string $channelId, string $account): ChatChannelMemberChange|Refusal
    {
        return $this->channels->removeMember(SlackSettings::read($this->context->settings), $channelId, $account);
    }

    /**
     * Verify a call Slack posted, then name the record it is about; the address check is to be answered
     * with its challenge.
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     */
    #[\Override]
    public function verify(IncomingWebhook $call): WebhookVerification|Refusal
    {
        $proven = $this->proof->prove($call, SlackSettings::read($this->context->settings));
        if ($proven !== true) {
            return $proven;
        }
        $event = SlackEvent::read($call->body);
        if (is_string($event)) {
            return WebhookVerification::refused($event);
        }

        return WebhookVerification::verified($event->recordKey, $event->challenge, $event->eventId);
    }

    /**
     * What is kept of a call ({@see KeptEvent}).
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     */
    #[\Override]
    public function redact(IncomingWebhook $call): string
    {
        return KeptEvent::of($call);
    }

    /**
     * Slack calls are never verified by asking the sender: each is signed.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     */
    #[\Override]
    public function verifyWithSender(IncomingWebhook $call): WebhookVerification
    {
        return WebhookVerification::refused('Slack signs every call, so none is asked back.');
    }

    /**
     * Handle a verified call: a message a person sent in the app's direct messages is handed to the core as a
     * reply, and word that the app's token no longer works is warned of; every other event needs nothing done.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     * @return WebhookResult|Refusal A refusal with code `unavailable` when the core cannot take a reply now, so
     *                               the call is handled again.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time to post the core's words back.
     */
    #[\Override]
    public function handle(IncomingWebhook $call): WebhookResult|Refusal
    {
        $event = SlackEvent::read($call->body);
        if (is_string($event)) {
            return new WebhookResult('The call is not one of Slack\'s Events API, so nothing was done.');
        }
        if ($event->type === SlackEvent::URL_VERIFICATION) {
            return new WebhookResult('Slack checked the app\'s address.');
        }
        if ($event->type === SlackEvent::APP_RATE_LIMITED) {
            $this->log->warning('Slack held back events to the app, which was over its limit', ['plugin' => $this->context->name]);

            return new WebhookResult('Slack says it held back events, because the app was over its limit.');
        }
        if ($event->eventType === self::MESSAGE) {
            return $this->reply($call);
        }
        if (in_array($event->eventType, self::TOKEN_GONE, true)) {
            $this->log->warning('The Slack app was removed or its token revoked', ['plugin' => $this->context->name, 'event' => $event->eventType]);

            return new WebhookResult('Slack says the app was removed from the workspace or its token revoked, so nothing can be posted until it is installed again and the new token set.');
        }

        return new WebhookResult("Slack's {$event->eventType} event needs nothing done.");
    }

    /**
     * Hand a message a person sent in the app's direct messages to the core as a reply, and post back where it
     * was typed what the core says of one it did not place. Anything else of the `message` event is ignored.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     * @return WebhookResult|Refusal A refusal with code `unavailable` when the core cannot take it now.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time to post the words back.
     */
    private function reply(IncomingWebhook $call): WebhookResult|Refusal
    {
        $data = json_decode($call->body, true, 32);
        $event = is_array($data) && is_array($data['event'] ?? null) ? $data['event'] : [];
        $channel = $event['channel'] ?? null;
        $user = $event['user'] ?? null;
        if (($event['channel_type'] ?? null) !== 'im' || isset($event['bot_id']) || isset($event['subtype'])
            || ! is_string($channel) || preg_match(self::DIRECT_CHANNEL, $channel) !== 1 || ! is_string($user) || preg_match(SlackEvent::ACCOUNT_ID, $user) !== 1) {
            return new WebhookResult('A message that is not a person\'s in the app\'s direct messages needs nothing done.');
        }
        $thread = $event['thread_ts'] ?? null;
        $thread = is_string($thread) && preg_match('/^\d+\.\d+$/', $thread) === 1 ? $thread : null;
        $files = $event['files'] ?? null;
        $text = $event['text'] ?? null;
        $taken = $this->replies->receive(new IncomingReply(
            $thread === null ? null : $channel.':'.$thread,
            $user,
            is_string($text) ? SlackText::plain($text) : '',
            is_array($files) ? count($files) : 0,
            false,
            $call->receivedAt,
        ));
        if ($taken instanceof Refusal) {
            return $taken;
        }
        if ($taken->placed) {
            return new WebhookResult('A reply in a direct message was handed in and placed.');
        }
        $this->tell($channel, $thread, $taken);

        return new WebhookResult('A reply in a direct message was handed in and not placed.');
    }

    /**
     * Post back, where a reply was typed, what the core says of one it did not place; nothing where it says
     * nothing. A post Slack refuses is logged and not tried again.
     *
     * @param  string  $channel  The direct message's channel.
     * @param  ?string  $thread  The thread it was typed in; null for none.
     * @param  ReplyReceived  $taken  What the core answered.
     *
     * @throws PluginTimedOut When Slack cannot be reached in time.
     */
    private function tell(string $channel, ?string $thread, ReplyReceived $taken): void
    {
        $settings = SlackSettings::read($this->context->settings);
        if ($taken->words === null || $settings->callRefusal() !== null) {
            return;
        }
        $result = $this->api->write('chat.postMessage', [
            'channel' => $channel,
            'text' => $taken->words,
            ...($thread === null ? [] : ['thread_ts' => $thread]),
            'unfurl_links' => false,
            'unfurl_media' => false,
        ], (string) $settings->botToken);
        if ($result instanceof Refusal || $result['ok'] !== true) {
            $this->log->warning('Slack did not take the words about a reply that was not placed', ['plugin' => $this->context->name]);
        }
    }

    /**
     * The destinations kept in the plugin's memory, or null where none are, or what is kept is not a list of them,
     * each its id, name, private flag and most characters of its description: an entry of any other shape,
     * such as one kept before the most was, is not kept, so Slack is asked again.
     *
     * @param  ?string  $kept  The value kept.
     * @return ?list<MessageDestination>
     */
    private static function readKeptDestinations(?string $kept): ?array
    {
        $values = $kept === null ? null : json_decode($kept, true);
        if (! is_array($values) || ! array_is_list($values)) {
            return null;
        }
        $places = [];
        foreach ($values as $value) {
            if (! is_array($value) || ! array_is_list($value) || count($value) !== 4 || ! is_string($value[0]) || ! is_string($value[1]) || ! is_bool($value[2]) || ! is_int($value[3])) {
                return null;
            }
            try {
                $places[] = new MessageDestination($value[0], $value[1], $value[2], $value[3]);
            } catch (PluginNonsense) {
                return null;
            }
        }

        return $places;
    }

    /**
     * The words a notification of the message shows: its subject on a line of its own, then its text,
     * each with `&`, `<` and `>` escaped as Slack documents, so nothing in either is read as a mention, a
     * channel or a link.
     *
     * @param  OutgoingMessage  $message  The message.
     */
    private static function text(OutgoingMessage $message): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], self::shown($message));
    }

    /**
     * What the message shows: one block of rich text, which Slack draws as written, every character of
     * it, with nothing read as formatting or a mention, and nothing to escape. Each word that is a whole
     * `https://` address is a link element whose text is the address itself; the words between are plain
     * runs of text.
     *
     * @param  OutgoingMessage  $message  The message.
     * @return list<array{type: string, elements: list<array{type: string, elements: list<array{type: string, text: string, url?: string}>}>}>
     */
    private static function blocks(OutgoingMessage $message): array
    {
        $elements = [];
        $run = '';
        foreach (preg_split('/(\s+)/u', self::shown($message), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
            if (! self::isAddress($piece)) {
                $run .= $piece;

                continue;
            }
            if ($run !== '') {
                $elements[] = self::element($run, false);
                $run = '';
            }
            $elements[] = self::element($piece, true);
        }
        if ($run !== '' || $elements === []) {
            $elements[] = self::element($run, false);
        }

        return [['type' => 'rich_text', 'elements' => [['type' => 'rich_text_section', 'elements' => $elements]]]];
    }

    /**
     * One element of a section of rich text: a plain run, or a link whose text is its address.
     *
     * @param  string  $text  The run, or the address.
     * @param  bool  $link  Whether it is a link.
     * @return array{type: string, text: string, url?: string}
     */
    private static function element(string $text, bool $link): array
    {
        return $link ? ['type' => 'link', 'url' => $text, 'text' => $text] : ['type' => 'text', 'text' => $text];
    }

    /**
     * Whether a word is a whole `https://` address with a host.
     *
     * @param  string  $word  The word, with no space in it.
     */
    private static function isAddress(string $word): bool
    {
        return str_starts_with($word, 'https://')
            && filter_var($word, FILTER_VALIDATE_URL) !== false
            && (parse_url($word, PHP_URL_HOST) ?? '') !== '';
    }

    /**
     * A message's words as written: its subject on a line of its own, then its text.
     *
     * @param  OutgoingMessage  $message  The message.
     */
    private static function shown(OutgoingMessage $message): string
    {
        $subject = $message->subject === null || trim($message->subject) === '' ? '' : trim($message->subject)."\n";

        return $subject.$message->text;
    }

    /**
     * The refusal of a message this transport cannot carry.
     *
     * @param  string  $why  Why, for the developer.
     */
    private static function channelUnsupported(string $why): Refusal
    {
        return new Refusal(RefusalCode::ChannelUnsupported, 'This message could not be delivered by Slack.', $why);
    }
}
