<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Contracts\Notifications\NotificationSwitches;
use App\Http\Resources\Messages\Notification;
use App\Services\Notifications\NotificationRoles;
use App\Services\Notifications\NotificationWordings;
use App\Support\Notifications\NotificationEntry;
use App\Support\Refusal;

/**
 * Turn a notification off for the whole organization (docs/design.md NTF-1, MIG-42), with a recent
 * reauthentication. A notification is off until an admin turns it on, and one that is off is sent to nobody.
 * One that is always enabled has no switch and is refused with `invalidArgument`. A notification already off
 * is left as it is.
 */
final readonly class DisableNotification
{
    /**
     * @param  NotificationSwitches  $switches  Turns it.
     * @param  NotificationWordings  $wordings  Its wording and destinations, for the answer.
     * @param  NotificationRoles  $roles  The roles it tells, for the answer.
     */
    public function __construct(
        private NotificationSwitches $switches,
        private NotificationWordings $wordings,
        private NotificationRoles $roles,
    ) {}

    /**
     * Turn it off, and answer the notification as it now stands.
     *
     * @param  NotificationEntry  $notificationKey  The notification the path named.
     * @return Notification|Refusal A refusal with code `invalidArgument` for one that is always enabled, or
     *                              `unavailable` while another change of it is still being saved.
     */
    public function __invoke(NotificationEntry $notificationKey): Notification|Refusal
    {
        $set = $this->switches->set($notificationKey, false);
        if ($set instanceof Refusal) {
            return $set;
        }

        return Notification::read($notificationKey, $this->roles, $this->wordings, $this->switches);
    }
}
