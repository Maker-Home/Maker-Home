<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageState;
use App\Notifications\Notifications\CatalogueNotification;
use App\Support\Notifications\Destination;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\WordingRenderer;
use App\Support\Refusal;
use Illuminate\Contracts\Notifications\Dispatcher;
use Psr\Log\LoggerInterface;

/**
 * Sends one notification on one channel (docs/design.md MSG-1, MSG-8, NTF-6, R42): what every channel
 * class does.
 *
 * The message is recorded first, waiting, with its plain parameters; its public id is the idempotency
 * key the transport is given, so a run that stopped after handing it over hands it over again without
 * sending twice. A message recorded already for the same cause, notification, recipient and channel
 * that a transport took is not sent again; one that failed is not tried again, and the next channel is.
 * The wording is filled in only for the transport, so the body, and any secret in it, is never stored
 * and never logged. When no transport takes it, the message is marked failed and the notification is
 * handed to the next channel allowed.
 */
final readonly class MessageDelivery
{
    /**
     * @param  Destinations  $destinations  Where it goes.
     * @param  MessageRecords  $records  The record of messages.
     * @param  MessageTransports  $transports  The transport that carries it.
     * @param  NotificationWordings  $wordings  The wording.
     * @param  WordingRenderer  $renderer  Fills the wording in.
     * @param  Dispatcher  $notifications  Sends the notification on the next channel.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private Destinations $destinations,
        private MessageRecords $records,
        private MessageTransports $transports,
        private NotificationWordings $wordings,
        private WordingRenderer $renderer,
        private Dispatcher $notifications,
        private LoggerInterface $log,
    ) {}

    /**
     * Send it on the channel, and on the next one when this fails.
     *
     * @param  Channel  $channel  The channel.
     * @param  Recipient  $recipient  Who it goes to.
     * @param  CatalogueNotification  $notification  The notification.
     *
     * @throws \JsonException When a parameter cannot be written as JSON.
     */
    public function deliver(Channel $channel, Recipient $recipient, CatalogueNotification $notification): void
    {
        $entry = $notification->entry;
        $destination = $this->destinations->for($channel, $recipient);
        if ($destination === null) {
            $this->fallBack($channel, $recipient, $notification);

            return;
        }
        $dedupeKey = self::dedupeKey($notification->origin, $entry->key, $recipient, $channel);
        $message = $this->records->findByDedupe($dedupeKey)
            ?? $this->records->record($entry->key, $recipient, $channel, $destination, $entry->recordedParameters($notification->target), $dedupeKey);
        if ($message->state === MessageState::Failed) {
            $this->fallBack($channel, $recipient, $notification);

            return;
        }
        if ($message->state !== MessageState::Waiting) {
            return;
        }
        $context = ['messageId' => $message->public_id, 'notificationKey' => $entry->key, 'channel' => $channel->value];
        $handed = $this->transports->for($channel, $destination);
        if ($handed === null) {
            $this->records->markFailed($message, null);
            $this->log->warning('No transport carries the message', $context);
            $this->fallBack($channel, $recipient, $notification);

            return;
        }
        $rendered = $this->renderer->render($this->wordings->wordingOf($entry, $channel), $notification->target->values());
        $sent = $handed->transport->send(new OutgoingMessage(
            $message->public_id,
            $channel->carriedAs(),
            self::recipientOf($destination),
            $rendered->subject,
            $rendered->text,
            $rendered->html,
        ));
        $recordId = (int) $handed->provider->recordId;
        if ($sent instanceof Refusal) {
            $this->records->markFailed($message, $recordId);
            $this->log->warning('A transport refused the message', [...$context, 'providerId' => $handed->provider->id->value, 'code' => $sent->code->value]);
            $this->fallBack($channel, $recipient, $notification);

            return;
        }
        $this->records->markSent($message, $recordId, $sent);
        $this->log->info('Message sent', [...$context, 'providerId' => $handed->provider->id->value]);
    }

    /**
     * The fingerprint of one message: what caused it, the notification, the recipient and the channel.
     *
     * @param  string  $origin  The public id of what caused it.
     * @param  string  $notificationKey  The notification.
     * @param  Recipient  $recipient  Who it goes to.
     * @param  Channel  $channel  The channel.
     */
    public static function dedupeKey(string $origin, string $notificationKey, Recipient $recipient, Channel $channel): string
    {
        return hash('sha256', implode("\n", [$origin, $notificationKey, $recipient->identity(), $channel->value]));
    }

    /**
     * Hand the notification to the next channel allowed, if there is one.
     *
     * @param  Channel  $failed  The channel that failed.
     * @param  Recipient  $recipient  Who it goes to.
     * @param  CatalogueNotification  $notification  The notification.
     */
    private function fallBack(Channel $failed, Recipient $recipient, CatalogueNotification $notification): void
    {
        $next = $notification->channelAfter($failed);
        if ($next === null) {
            if (! $notification->isTest) {
                $this->log->warning('No channel reached the recipient', ['notificationKey' => $notification->entry->key, 'channel' => $failed->value, 'personId' => $recipient->person?->public_id]);
            }

            return;
        }
        $this->notifications->sendNow($recipient, $notification, [$next]);
    }

    /**
     * The transport's recipient of a destination.
     *
     * @param  Destination  $destination  Where it goes.
     */
    private static function recipientOf(Destination $destination): MessageRecipient
    {
        return $destination->place !== null ? MessageRecipient::place($destination->place) : MessageRecipient::person((string) $destination->address);
    }
}
