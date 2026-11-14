<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Messages\SendNotificationTestRequest;
use App\Services\Notifications\CatalogueNotifier;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Notifications\NotificationEntry;
use App\Support\Refusal;

/**
 * Send one version of a notification to the caller, and to nobody else, by the first of its channels that
 * carries that version and reaches the caller (docs/design.md NTF-1, D201), filled in with its made-up
 * values. A post to a shared place is tested by the first channel to a person that carries the version,
 * a direct message for the short one, and never posted. A repeat with the same idempotency key is answered as the first and sends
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
     * @param  SendNotificationTestRequest  $request  The version.
     * @param  NotificationEntry  $notificationKey  The notification the path named.
     * @return null|Refusal A refusal with code `malformed` for a version none of the notification's
     *                      channels carries; `noWorkingChannel` when the caller has no working address on
     *                      a channel the test would go by, which a caller with no person never has, or no
     *                      transport carries it; `unavailable` when the transport refused
     *                      the test or could not be reached.
     */
    public function __invoke(SendNotificationTestRequest $request, NotificationEntry $notificationKey): ?Refusal
    {
        $version = $request->version();
        if (! $notificationKey->carries($version)) {
            return StandardRefusals::malformed(['version' => "The notification has no {$version->value} version: none of its channels carries it."]);
        }
        $personId = Caller::of($request)->personId;
        $admin = $personId === null ? null : $this->people->find($personId->value);
        if ($admin === null) {
            return new Refusal(RefusalCode::NoWorkingChannel, 'You have no working address on a channel that carries this version.', 'Only a person has addresses; this caller has none.');
        }
        $sent = $this->notifier->sendTest($notificationKey, $admin, $version);

        return $sent instanceof Refusal ? $sent : null;
    }
}
