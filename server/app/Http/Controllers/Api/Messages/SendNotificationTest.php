<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Messages\SendNotificationTestRequest;
use App\Models\People\Person;
use App\Services\Notifications\CatalogueNotifier;
use App\Services\Notifications\TestRecipients;
use App\Support\Api\Caller;
use App\Support\Api\InputRecords;
use App\Support\Api\StandardRefusals;
use App\Support\Notifications\NotificationEntry;
use App\Support\Refusal;

/**
 * Send one version of a notification to the caller, and to nobody else, by the first of its channels that
 * carries that version and reaches the caller (NTF-1), filled in with its made-up
 * values. A post to a destination is tested by the first channel to a person that carries the version,
 * a direct message for the short one, and never posted. A repeat with the same idempotency key is answered
 * as the first and sends nothing (API-4). The message is recorded on the caller's own page, marked as a
 * test, and counts toward
 * no cap. A test that could not be sent is answered with the refusal the send gave, never as sent.
 * It goes instead to the person `toPersonId` names, to their own addresses, where the caller may see them;
 * a key that calls alone names the person, since it has no address (API-22). Nothing goes to an address
 * typed into the call.
 */
final readonly class SendNotificationTest
{
    /**
     * @param  CatalogueNotifier  $notifier  Sends it.
     * @param  TestRecipients  $recipients  Whom it goes to: the caller, or the person named.
     */
    public function __construct(
        private CatalogueNotifier $notifier,
        private TestRecipients $recipients,
    ) {}

    /**
     * Send it.
     *
     * @param  SendNotificationTestRequest  $request  The version, and whom it goes to.
     * @param  NotificationEntry  $notificationKey  The notification the path named.
     * @return null|Refusal A refusal with code `invalidArgument` for a version none of the notification's
     *                      channels carries, or naming `toPersonId` where nobody is named and no person
     *                      calls; `unknownReference` naming `toPersonId` for a person the caller may not see;
     *                      `channelUnsupported` when the caller has no working address on a channel the test
     *                      would go by, which a caller with no person never has, or no
     *                      transport carries it; `unavailable` when the transport refused
     *                      the test or could not be reached.
     */
    public function __invoke(SendNotificationTestRequest $request, NotificationEntry $notificationKey): ?Refusal
    {
        $version = $request->version();
        if (! $notificationKey->carries($version)) {
            return StandardRefusals::invalidArgument(['version' => "The notification has no {$version->value} version: none of its channels carries it."]);
        }
        $to = $this->recipients->of(Caller::of($request), InputRecords::of($request)->one('toPersonId', Person::class), Permission::MessagesNotificationEdit);
        if ($to instanceof Refusal) {
            return $to;
        }
        $sent = $this->notifier->sendTest($notificationKey, $to, $version);

        return $sent instanceof Refusal ? $sent : null;
    }
}
