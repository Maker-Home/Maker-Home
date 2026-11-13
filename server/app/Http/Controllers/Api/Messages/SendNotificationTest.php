<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Messages\SendNotificationTestRequest;
use App\Services\Notifications\CatalogueNotifier;
use App\Support\Api\Caller;
use App\Support\Notifications\NotificationEntry;
use App\Support\Refusal;

/**
 * Send a notification to the caller, and to nobody else, on one channel (docs/design.md NTF-1), filled
 * in with its made-up values. A repeat with the same idempotency key is answered as the first and sends
 * nothing (API-4). The message is recorded on the caller's own page, marked as a test, and counts toward
 * no cap. A test that could not be sent is answered with the refusal the send gave, never as sent (R81).
 */
final readonly class SendNotificationTest
{
    /**
     * @param  CatalogueNotifier  $notifier  Sends it.
     * @param  PersonRecords  $people  The caller's own record.
     */
    public function __construct(
        private CatalogueNotifier $notifier,
        private PersonRecords $people,
    ) {}

    /**
     * Send it.
     *
     * @param  SendNotificationTestRequest  $request  The channel.
     * @param  NotificationEntry  $notificationKey  The notification the path named.
     * @return null|Refusal A refusal with code `noWorkingChannel` when the caller has no working address
     *                      on the channel, which a caller with no person never has, or no transport carries
     *                      it; `unavailable` when the transport refused the test or could not be reached.
     */
    public function __invoke(SendNotificationTestRequest $request, NotificationEntry $notificationKey): ?Refusal
    {
        $personId = Caller::of($request)->personId;
        $admin = $personId === null ? null : $this->people->find($personId->value);
        if ($admin === null) {
            return new Refusal(RefusalCode::NoWorkingChannel, 'You have no working address on that channel.', 'Only a person has addresses; this caller has none.');
        }
        $sent = $this->notifier->sendTest($notificationKey, $admin, $request->channel());

        return $sent instanceof Refusal ? $sent : null;
    }
}
