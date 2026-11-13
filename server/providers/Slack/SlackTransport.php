<?php

declare(strict_types=1);

namespace Providers\Slack;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\MessageTransport;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\ProviderTimedOut;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SentMessage;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\MessageChannel;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Chat through one Slack workspace (docs/design.md MSG-1, SLK-1, SLK-2, SLK-7, SLK-11): the second
 * message transport, and the receiver of the events Slack posts to the app.
 *
 * It carries chat to one person, as a direct message from the app to their account (the account's id is
 * the address, as the core ties it), and to a shared place, as a post to a channel that its settings
 * name and to no other. Both go by `chat.postMessage` through {@see SlackApi}, with the text escaped as
 * Slack documents, so that nothing in it is read as a mention of everyone or a link, and no preview
 * unfurled. A repeated idempotency key is answered from the provider's own store with what the first
 * post answered, and posts nothing. An account or a channel Slack refuses is `noWorkingChannel`, so the
 * core tries the next channel; Slack over its limit, refusing the token or failing is `unavailable`, so
 * the message waits and is tried again (SLK-11); Slack out of reach is a time-out fault.
 *
 * It finds the account of a person by their email address ({@see accountFor()}), for the core to tie as
 * a match (D149). Calls are proven at the door ({@see EventProof}); the address check is answered with
 * its challenge ({@see challengeAnswer()}). An event changes nothing in this phase but for word that the
 * app was removed or its token revoked, which is warned of. Neither a message's text nor a call's body
 * is ever logged, and no refusal or fault carries a secret.
 */
final readonly class SlackTransport implements MessageTransport, WebhookReceiver
{
    /** The front of each store key under which a post is kept, by its idempotency key. */
    private const string SENT = 'sent:';

    /** Slack's errors of chat.postMessage that refuse the recipient or the message, as against the app or the call. */
    private const array REFUSES_RECIPIENT = ['channel_not_found', 'not_in_channel', 'is_archived', 'user_not_found', 'user_disabled', 'cannot_dm_bot', 'restricted_action', 'msg_too_long', 'no_text'];

    /** The events that say the app's token no longer works. */
    private const array TOKEN_GONE = ['app_uninstalled', 'tokens_revoked'];

    /**
     * @param  ProviderContext  $context  Its settings and its own store.
     * @param  SlackApi  $api  Slack's Web API.
     * @param  EventProof  $proof  Proves a call.
     * @param  ClockInterface  $clock  When a message is taken.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ProviderContext $context,
        private SlackApi $api,
        private EventProof $proof,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Ask Slack whom the token belongs to, which proves it and changes nothing, and say which workspace it
     * is and what of the settings is not yet right.
     *
     * @throws ProviderTimedOut When Slack cannot be reached in time.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        $settings = SlackSettings::read($this->context->settings);
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return new SelfTestOutcome(false, $refused->message);
        }
        $answer = $this->api->read('auth.test', [], (string) $settings->botToken);
        if ($answer instanceof Refusal) {
            return new SelfTestOutcome(false, $answer->message);
        }
        if ($answer['ok'] !== true) {
            return new SelfTestOutcome(false, 'Slack refused the token ('.SlackApi::errorOf($answer).'). Check the bot token and that the app is installed in the workspace.');
        }
        $team = is_string($answer['team'] ?? null) ? mb_substr(preg_replace('/[^\pL\pN .,&\'-]/u', '', $answer['team']) ?? '', 0, 100) : '';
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
     * @return SentMessage|Refusal A refusal with code `noWorkingChannel` for another channel, an address
     *                             that is not an account's id, a channel the settings do not name, or an
     *                             account or a channel Slack refuses; `unavailable` for settings that are
     *                             not complete, or Slack over its limit, refusing the token or failing.
     *
     * @throws ProviderTimedOut When Slack cannot be reached in time.
     */
    #[\Override]
    public function send(OutgoingMessage $message): SentMessage|Refusal
    {
        if ($message->channel !== MessageChannel::Chat) {
            return self::noWorkingChannel('This transport carries chat.');
        }
        $kept = $this->kept($message->idempotencyKey);
        if ($kept !== null) {
            return $kept;
        }
        $settings = SlackSettings::read($this->context->settings);
        $to = $message->to->place ?? (string) $message->to->address;
        if ($message->to->isPlace() ? ! $settings->allows($to) : preg_match(SlackEvent::ACCOUNT_ID, $to) !== 1) {
            return self::noWorkingChannel($message->to->isPlace() ? 'The channel is not one the provider\'s settings name.' : 'The recipient\'s address is not the id of a Slack account.');
        }
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $answer = $this->api->write('chat.postMessage', [
            'channel' => $to,
            'text' => self::text($message),
            'unfurl_links' => false,
            'unfurl_media' => false,
        ], (string) $settings->botToken);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if ($answer['ok'] !== true) {
            $error = SlackApi::errorOf($answer);

            return in_array($error, self::REFUSES_RECIPIENT, true)
                ? self::noWorkingChannel("Slack refused the message ({$error}).")
                : new Refusal(RefusalCode::Unavailable, "Slack did not take the message ({$error}).", 'The outside system refused the call for a reason that is not about the message.');
        }
        $channel = $answer['channel'] ?? null;
        $ts = $answer['ts'] ?? null;
        if (! is_string($channel) || ! is_string($ts) || preg_match('/^\d+\.\d+$/', $ts) !== 1) {
            return new Refusal(RefusalCode::Unavailable, 'Slack\'s answer to chat.postMessage is not what its documentation gives.', 'The outside system did not name the message it took.');
        }
        $sent = new SentMessage($channel.':'.$ts, $this->clock->now());
        $this->keep($message->idempotencyKey, $sent);

        return $sent;
    }

    /**
     * Find the Slack account of a person by their email address (SLK-2, D149), for the core to tie as a
     * match: `users.lookupByEmail`, as Slack documents it. A deactivated account and an app's own account
     * are no person's.
     *
     * @param  string  $emailAddress  The person's email address.
     * @return string|Refusal|null The account's id; null when no account in the workspace has the address;
     *                             a refusal with code `unavailable` for settings that are not complete, or
     *                             Slack refusing the token or failing.
     *
     * @throws ProviderTimedOut When Slack cannot be reached in time.
     */
    public function accountFor(string $emailAddress): string|Refusal|null
    {
        if (filter_var($emailAddress, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        $settings = SlackSettings::read($this->context->settings);
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $answer = $this->api->read('users.lookupByEmail', ['email' => $emailAddress], (string) $settings->botToken);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if ($answer['ok'] !== true) {
            $error = SlackApi::errorOf($answer);

            return $error === 'users_not_found' ? null : new Refusal(RefusalCode::Unavailable, "Slack did not look the address up ({$error}).", 'The outside system refused the call for a reason that is not about the address.');
        }
        $user = $answer['user'] ?? null;
        $id = is_array($user) ? ($user['id'] ?? null) : null;
        if (! is_string($id) || preg_match(SlackEvent::ACCOUNT_ID, $id) !== 1) {
            return new Refusal(RefusalCode::Unavailable, 'Slack\'s answer to users.lookupByEmail is not what its documentation gives.', 'The outside system did not name the account it found.');
        }

        return ($user['deleted'] ?? false) === true || ($user['is_bot'] ?? false) === true ? null : $id;
    }

    /**
     * Prove a call Slack posted, then name the record it is about.
     *
     * @param  IncomingCall  $call  The call as it arrived.
     */
    #[\Override]
    public function prove(IncomingCall $call): CallProof|Refusal
    {
        $proven = $this->proof->prove($call, SlackSettings::read($this->context->settings));
        if ($proven !== true) {
            return $proven;
        }
        $event = SlackEvent::read($call->body);

        return is_string($event) ? CallProof::refused($event) : CallProof::proven($event->recordKey);
    }

    /**
     * The answer to Slack's check of the app's address: the challenge the check carries, once the call is
     * proven. Slack saves the address only when the call is answered with it.
     *
     * @param  IncomingCall  $call  The call as it arrived, with its headers.
     * @return string|CallProof|Refusal|null The challenge; null when the call is proven and is not the
     *                                       check; a refused proof; a refusal with code `unavailable`
     *                                       when it cannot be told now.
     */
    public function challengeAnswer(IncomingCall $call): string|CallProof|Refusal|null
    {
        $proven = $this->proof->prove($call, SlackSettings::read($this->context->settings));
        if ($proven !== true) {
            return $proven;
        }
        $event = SlackEvent::read($call->body);

        return is_string($event) ? CallProof::refused($event) : $event->challenge;
    }

    /**
     * Slack calls are never proven by asking back: each is signed.
     *
     * @param  IncomingCall  $call  The call as stored.
     */
    #[\Override]
    public function askBack(IncomingCall $call): CallProof
    {
        return CallProof::refused('Slack signs every call, so none is asked back.');
    }

    /**
     * Process a proven call. Only word that the app's token no longer works is acted on, by a warning;
     * every other event needs nothing done in this phase.
     *
     * @param  IncomingCall  $call  The call as stored.
     */
    #[\Override]
    public function process(IncomingCall $call): ProcessedCall
    {
        $event = SlackEvent::read($call->body);
        if (is_string($event)) {
            return new ProcessedCall('The call is not one of Slack\'s Events API, so nothing was done.');
        }
        if ($event->type === SlackEvent::URL_VERIFICATION) {
            return new ProcessedCall('Slack checked the app\'s address.');
        }
        if ($event->type === SlackEvent::APP_RATE_LIMITED) {
            $this->log->warning('Slack held back events to the app, which was over its limit', ['provider' => $this->context->name]);

            return new ProcessedCall('Slack says it held back events, because the app was over its limit.');
        }
        if (in_array($event->eventType, self::TOKEN_GONE, true)) {
            $this->log->warning('The Slack app was removed or its token revoked', ['provider' => $this->context->name, 'event' => $event->eventType]);

            return new ProcessedCall('Slack says the app was removed from the workspace or its token revoked, so nothing can be posted until it is installed again and the new token set.');
        }

        return new ProcessedCall("Slack's {$event->eventType} event needs nothing done.");
    }

    /**
     * A message's text as Slack takes it: its subject in bold on a line of its own, then its text, each
     * with `&`, `<` and `>` escaped as Slack documents, so nothing in either is read as a mention, a
     * channel or a link.
     *
     * @param  OutgoingMessage  $message  The message.
     */
    private static function text(OutgoingMessage $message): string
    {
        $escape = static fn (string $text): string => str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
        $subject = $message->subject === null || trim($message->subject) === '' ? '' : '*'.$escape(trim($message->subject))."*\n";

        return $subject.$escape($message->text);
    }

    /**
     * What the first post under an idempotency key answered; null when there was none.
     *
     * @param  string  $idempotencyKey  The key.
     */
    private function kept(string $idempotencyKey): ?SentMessage
    {
        $kept = $this->context->store->get(self::SENT.$idempotencyKey);
        if (! is_array($kept) || ! is_string($kept['id'] ?? null) || ! is_string($kept['at'] ?? null)) {
            return null;
        }

        return new SentMessage($kept['id'], new \DateTimeImmutable($kept['at']));
    }

    /**
     * Keep what a post answered, under its idempotency key, in the caller's transaction, as every write to
     * the store is made.
     *
     * @param  string  $idempotencyKey  The key.
     * @param  SentMessage  $sent  The answer.
     */
    private function keep(string $idempotencyKey, SentMessage $sent): void
    {
        $this->context->store->put(self::SENT.$idempotencyKey, ['id' => $sent->providerMessageId, 'at' => $sent->sentAt->format(\DateTimeInterface::RFC3339_EXTENDED)]);
    }

    /**
     * The refusal of a message this transport cannot carry.
     *
     * @param  string  $why  Why, for the developer.
     */
    private static function noWorkingChannel(string $why): Refusal
    {
        return new Refusal(RefusalCode::NoWorkingChannel, 'This message could not be delivered by Slack.', $why);
    }
}
