<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\NotificationGroups;
use App\Contracts\Notifications\NotificationReason;
use App\Contracts\Notifications\Notifier;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageState;
use App\Enums\Notifications\WordingVersion;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Notifications\Notifications\CatalogueNotification;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationSettings;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * Sends notifications of the catalogue through Laravel's notification system (docs/design.md NTF-1,
 * NTF-6, MSG-2, R81): the {@see Notifier} every part uses, the send on the next channel when a message
 * bounced, and an admin's test send.
 *
 * Each is sent at once, in the process that asks, and never inside a transaction: a transport is called
 * before it returns, and a transaction rolled back after a transport took a message would take its
 * record with it, so a retry would make a new idempotency key and send it twice. So `send()` throws
 * when one is open. A hook's notifications are sent in the worker that runs the notifications part's
 * listener, so a send that could not be made now is tried again with the listener's job. A notice that
 * goes everywhere is sent on each channel on its own, so one channel waiting holds up no other. A
 * notice to people never goes to a destination, and a post to a destination never to a person (SLK-9).
 *
 * A notification whose group is off for the organization ({@see NotificationGroups}, NTF-1, MIG-42) is held:
 * sent on no channel and recorded nowhere, as a notice sent on no channel is, with one line in the log. A
 * notice a person asked for in the moment (a sign-in link, a confirmation code, an undo) and an admin's own
 * message go whatever their group says, and so does a test send.
 *
 * The test send is the one exception to the transaction rule: an operation sends it, and the API layer
 * runs every operation in one transaction. A repeat with the same idempotency key is answered from the
 * kept answer and sends nothing, and a test send falls back to nothing, so what a rollback can cost is
 * the record of one test.
 */
final readonly class CatalogueNotifier implements Notifier
{
    /**
     * @param  NotificationCatalogue  $catalogue  The notifications.
     * @param  ChannelChoice  $choice  Decides the channels.
     * @param  Dispatcher  $notifications  Laravel's notification system.
     * @param  MessageRecords  $records  Finds a test send's message.
     * @param  PublicIdGenerator  $ids  The origin of a test send.
     * @param  Container  $container  Makes a notification's reason check.
     * @param  ConnectionResolverInterface  $connections  Whether a transaction is open. Its default connection is asked at each call.
     * @param  NotificationGroups  $groups  Whether a notification's group is on.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private NotificationCatalogue $catalogue,
        private ChannelChoice $choice,
        private Dispatcher $notifications,
        private MessageRecords $records,
        private PublicIdGenerator $ids,
        private Container $container,
        private ConnectionResolverInterface $connections,
        private NotificationGroups $groups,
        private LoggerInterface $log,
    ) {}

    /**
     * Send one notification to one recipient.
     *
     * @param  string  $key  The notification's key.
     * @param  NotificationTarget  $target  The recipient and the values.
     * @param  string  $origin  The public id of what caused it.
     *
     * @throws \LogicException When no notification has the key, when a transaction is open, or when the
     *                         recipient is a destination for a notice to people or a person for a post.
     * @throws MessageNotYetSent When a transport could not take a message now, which waits to be tried
     *                           again with the same origin.
     */
    #[\Override]
    public function send(string $key, NotificationTarget $target, string $origin): void
    {
        $notification = $this->notification($key, $target, $origin);
        if ($this->held($notification->entry)) {
            return;
        }
        $via = $notification->via($target->recipient);
        if ($via === []) {
            $this->log->info('Notification sent on no channel', ['notificationKey' => $key, 'personId' => $target->recipient->person?->public_id]);

            return;
        }
        $waiting = null;
        foreach ($notification->entry->everywhere ? array_map(static fn (string $channel): array => [$channel], $via) : [$via] as $channels) {
            try {
                $this->notifications->sendNow($target->recipient, $notification, $channels);
            } catch (MessageNotYetSent $notYet) {
                $waiting ??= $notYet;
            }
        }
        if ($waiting !== null) {
            throw $waiting;
        }
    }

    /**
     * Send a notification again on the channel after the one a message of it failed on, such as an email
     * that bounced (NTF-6). The message's id is what caused it, so a second report of the same bounce
     * sends nothing more.
     *
     * @param  string  $key  The notification's key.
     * @param  NotificationTarget  $target  The recipient and the values.
     * @param  string  $failedMessageId  The public id of the message that failed.
     * @param  Channel  $failed  The channel it failed on.
     *
     * @throws \LogicException As {@see send()} does.
     * @throws MessageNotYetSent As {@see send()} does.
     */
    public function sendInstead(string $key, NotificationTarget $target, string $failedMessageId, Channel $failed): void
    {
        $notification = $this->notification($key, $target, $failedMessageId);
        if ($this->held($notification->entry)) {
            return;
        }
        $next = $notification->channelAfter($failed);
        if ($next === null) {
            $this->log->info('No other channel to send a failed message on', ['notificationKey' => $key, 'messageId' => $failedMessageId, 'personId' => $target->recipient->person?->public_id]);

            return;
        }
        $this->notifications->sendNow($target->recipient, $notification, [$next]);
    }

    /**
     * Send an admin one version of a notification's wording, filled with its made-up values (NTF-1, D201,
     * R81): to them and to nobody else, recorded as a test, by the first of the notification's channels
     * that carries the version and reaches the admin. A destination is never one, since a test goes to
     * the admin alone: where every channel of the notification that carries the version is a shared
     * destination, as for a post, the test goes by the first channel to a person that carries it, so a post's
     * short version is tested by a direct message.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  Person  $admin  The admin.
     * @param  WordingVersion  $version  The version.
     * @return Message|Refusal The message, as recorded; a refusal with code `channelUnsupported` when the
     *                         admin has no working address on a channel it would go by, or no transport
     *                         carries it; `unavailable` when the transport refused it or could not be
     *                         reached.
     */
    public function sendTest(NotificationEntry $entry, Person $admin, WordingVersion $version): Message|Refusal
    {
        $recipient = Recipient::person($admin);
        $toPeople = static fn (Channel $channel): bool => ! $channel->isShared();
        $candidates = array_filter($entry->channelsCarrying($version), $toPeople);
        if ($candidates === []) {
            $candidates = array_filter(Channel::cases(), static fn (Channel $channel): bool => $toPeople($channel) && $channel->carries() === $version);
        }
        $channel = null;
        foreach ($candidates as $carrying) {
            if ($this->choice->works($entry, $carrying, $recipient)) {
                $channel = $carrying;

                break;
            }
        }
        if ($channel === null) {
            return self::channelUnsupported();
        }
        $origin = $this->ids->next()->value;
        $target = new NotificationTarget($recipient, array_intersect_key($entry->samples, array_flip($entry->plainParameters())), array_intersect_key($entry->samples, array_flip($entry->secretParameters)));
        $this->notifications->sendNow($recipient, new CatalogueNotification($entry, $target, $origin, $this->choice, null, true), [CatalogueNotification::channelClass($channel)]);
        $message = $this->records->findByDedupe(MessageDelivery::dedupeKey($origin, $entry->key, $recipient, $channel))
            ?? throw new \LogicException('A test send records its message.');
        if ($message->state !== MessageState::Failed) {
            return $message;
        }

        return $message->plugin_id === null
            ? self::channelUnsupported()
            : new Refusal(RefusalCode::Unavailable, 'The test could not be sent now. Try again shortly.', 'The message transport refused the test, or could not be reached.');
    }

    /**
     * The notification of a key to one recipient, with its reason check, checked against where it may go.
     *
     * @param  string  $key  The notification's key.
     * @param  NotificationTarget  $target  The recipient and the values.
     * @param  string  $origin  The public id of what caused it.
     *
     * @throws \LogicException When no notification has the key, a transaction is open, or the recipient
     *                         is not of the notification's audience.
     */
    private function notification(string $key, NotificationTarget $target, string $origin): CatalogueNotification
    {
        if ($this->connections->connection()->transactionLevel() > 0) {
            throw new \LogicException("The notification {$key} is sent outside any transaction, since a transport is called before the send returns.");
        }
        $entry = $this->catalogue->find($key) ?? throw new \LogicException("No notification has the key {$key}.");
        // A secret handed under a name the entry does not call secret would be kept unmasked (MSG-8, LOG-3).
        $undeclared = array_values(array_diff(array_keys($target->secrets), $entry->secretParameters));
        if ($undeclared !== []) {
            throw new \LogicException("The notification {$key} is handed secrets it does not declare secret: ".implode(', ', $undeclared).'.');
        }
        if (($target->recipient->destination !== null) === $entry->audience->isPersonal()) {
            throw new \LogicException("The notification {$key}: a notice to people never goes to a destination, and a post to a destination never to a person (SLK-9).");
        }
        $reason = $entry->reason === null ? null : $this->container->make($entry->reason);
        if (! $reason instanceof NotificationReason && $reason !== null) {
            throw new \LogicException("The reason check of {$key} is not a notification reason.");
        }

        return new CatalogueNotification($entry, $target, $origin, $this->choice, $reason);
    }

    /**
     * Whether a notification is held because its group is off, saying so in the log: never one that is sent
     * whatever its group says ({@see NotificationEntry::alwaysSent()}).
     *
     * @param  NotificationEntry  $entry  The notification.
     */
    private function held(NotificationEntry $entry): bool
    {
        if ($entry->alwaysSent() || $entry->group === null || $this->groups->isOn($entry->group)) {
            return false;
        }
        $this->log->info('Notification held: its group is off', ['notificationKey' => $entry->key, 'settingKey' => NotificationSettings::groupOnKey($entry->group), 'group' => $entry->group->value]);

        return true;
    }

    /**
     * The refusal of a test send on a channel the admin cannot be reached on.
     */
    private static function channelUnsupported(): Refusal
    {
        return new Refusal(RefusalCode::ChannelUnsupported, 'You have no working address on a channel that carries this version.', 'The caller has no address that is not on the do-not-send list on a channel to a person that carries the version, or no transport carries it.');
    }
}
