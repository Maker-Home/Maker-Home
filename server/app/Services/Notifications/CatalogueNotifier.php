<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\NotificationReason;
use App\Contracts\Notifications\Notifier;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\Channel;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Notifications\Notifications\CatalogueNotification;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Notifications\Dispatcher;
use Psr\Log\LoggerInterface;

/**
 * Sends notifications of the catalogue through Laravel's notification system (docs/design.md NTF-1,
 * NTF-6, MSG-2): the {@see Notifier} every part uses, and an admin's test send.
 *
 * Each is sent at once, in the process that asks: a hook's are sent in the worker that runs the
 * notifications part's listener, so a send that fails is tried again with the listener's job.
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
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private NotificationCatalogue $catalogue,
        private ChannelChoice $choice,
        private Dispatcher $notifications,
        private MessageRecords $records,
        private PublicIdGenerator $ids,
        private Container $container,
        private LoggerInterface $log,
    ) {}

    /**
     * Send one notification to one recipient.
     *
     * @param  string  $key  The notification's key.
     * @param  NotificationTarget  $target  The recipient and the values.
     * @param  string  $origin  The public id of what caused it.
     *
     * @throws \LogicException When no notification has the key.
     */
    #[\Override]
    public function send(string $key, NotificationTarget $target, string $origin): void
    {
        $entry = $this->catalogue->find($key) ?? throw new \LogicException("No notification has the key {$key}.");
        $reason = $entry->reason === null ? null : $this->container->make($entry->reason);
        if (! $reason instanceof NotificationReason && $reason !== null) {
            throw new \LogicException("The reason check of {$key} is not a notification reason.");
        }
        $notification = new CatalogueNotification($entry, $target, $origin, $this->choice, $reason);
        if ($notification->via($target->recipient) === []) {
            $this->log->info('Notification sent on no channel', ['notificationKey' => $key, 'personId' => $target->recipient->person?->public_id]);

            return;
        }
        $this->notifications->sendNow($target->recipient, $notification);
    }

    /**
     * Send an admin a notification on one channel, filled with its made-up values (NTF-1): to them and to
     * nobody else.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  Person  $admin  The admin.
     * @param  Channel  $channel  The channel.
     * @return Message|Refusal The message, as recorded; a refusal with code `noWorkingChannel` when the
     *                         admin has no working address on the channel, or the notification does not
     *                         use it.
     */
    public function sendTest(NotificationEntry $entry, Person $admin, Channel $channel): Message|Refusal
    {
        $recipient = Recipient::person($admin);
        if (! $entry->uses($channel) || $channel->isShared() || ! $this->choice->works($channel, $recipient)) {
            return new Refusal(RefusalCode::NoWorkingChannel, 'You have no working address on that channel.', 'The caller has no address on the channel that is not on the do-not-send list, or the notification does not use the channel.');
        }
        $origin = $this->ids->next()->value;
        $target = new NotificationTarget($recipient, array_intersect_key($entry->samples, array_flip($entry->plainParameters())), array_intersect_key($entry->samples, array_flip($entry->secretParameters)));
        $this->notifications->sendNow($recipient, new CatalogueNotification($entry, $target, $origin, $this->choice, null, true), [CatalogueNotification::channelClass($channel)]);

        return $this->records->findByDedupe(MessageDelivery::dedupeKey($origin, $entry->key, $recipient, $channel))
            ?? throw new \LogicException('A test send records its message.');
    }
}
