<?php

declare(strict_types=1);

namespace App\Listeners\Notifications;

use App\Contracts\Hooks\HookListener;
use App\Contracts\People\PersonRepository;
use App\Services\Notifications\CatalogueNotifier;
use App\Services\Notifications\MessageRecords;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * Sends a bounced notice on the person's next channel (docs/design.md NTF-6, MSG-6): the notifications
 * part's listener for `message.bounced`. A message that came back did not arrive, so the notification it
 * was is sent again on the channel after the one it bounced on, filled with the plain values its record
 * kept, and named after the bounced message, so a second report of the same bounce, or the hook
 * delivered twice, sends it once.
 *
 * Only what can be made again is sent: a notification with no secret value (a link's secret is kept
 * nowhere, so a bounced link is asked for again), sent to the person at their own addresses. A message
 * to one address of theirs, such as the old address of a changed sign-in, has no next channel, and a
 * test send is not sent again. Nothing is sent about a person who no longer stands.
 */
final readonly class SendInsteadOfBounced implements HookListener
{
    /**
     * @param  MessageRecords  $records  The bounced message.
     * @param  NotificationCatalogue  $catalogue  The notification it was.
     * @param  PersonRepository  $people  The person it was for and their address.
     * @param  CatalogueNotifier  $notifier  Sends it on the next channel.
     */
    public function __construct(
        private MessageRecords $records,
        private NotificationCatalogue $catalogue,
        private PersonRepository $people,
        private CatalogueNotifier $notifier,
    ) {}

    /**
     * Send the bounced notice on the next channel, where it can be.
     *
     * @param  HookAnnouncement  $hook  The `message.bounced` hook.
     *
     * @throws \JsonException When the message's stored values are not JSON, which only a broken row is.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $messageId = $hook->ids['messageId'] ?? null;
        $message = $messageId === null ? null : $this->records->find($messageId);
        $entry = $message?->notification_key === null ? null : $this->catalogue->find($message->notification_key);
        $personId = $hook->ids['personId'] ?? null;
        $person = $personId === null ? null : $this->people->find($personId);
        if ($message === null || $entry === null || $person === null || $message->test || $entry->secretParameters !== []) {
            return;
        }
        if ($message->address === null || mb_strtolower($message->address) !== mb_strtolower((string) $this->people->getEmail($person)?->value)) {
            return;
        }
        $this->notifier->sendInstead($entry->key, new NotificationTarget(Recipient::person($person), $message->parameterValues()), $message->public_id, $message->channel);
    }
}
