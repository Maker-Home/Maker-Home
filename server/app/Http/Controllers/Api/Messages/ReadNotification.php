<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Http\Resources\Messages\Notification;
use App\Services\Notifications\NotificationRoles;
use App\Services\Notifications\NotificationWordings;
use App\Support\Notifications\NotificationEntry;

/**
 * Read one notification of the catalogue (docs/design.md NTF-1).
 *
 * Its wording on each channel is the one an admin saved, or the default its part declares where none was
 * saved. A key the catalogue does not declare is not found.
 */
final readonly class ReadNotification
{
    /**
     * @param  NotificationWordings  $wordings  Its wording and shared places.
     * @param  NotificationRoles  $roles  The roles it tells.
     */
    public function __construct(
        private NotificationWordings $wordings,
        private NotificationRoles $roles,
    ) {}

    /**
     * The notification.
     *
     * @param  NotificationEntry  $notificationKey  The notification the path named.
     */
    public function __invoke(NotificationEntry $notificationKey): Notification
    {
        return Notification::of($notificationKey, $this->roles->roleIdsOf($notificationKey), $this->wordings->wordingsOf($notificationKey), $this->wordings->sharedPlacesOf($notificationKey));
    }
}
