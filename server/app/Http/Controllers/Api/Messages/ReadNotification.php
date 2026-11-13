<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Http\Resources\Messages\Notification;
use App\Services\Notifications\NotificationWordings;
use App\Support\Notifications\NotificationEntry;

/**
 * Read one notification of the catalogue (docs/design.md NTF-1).
 */
final readonly class ReadNotification
{
    /**
     * @param  NotificationWordings  $wordings  Its wording and shared places.
     */
    public function __construct(private NotificationWordings $wordings) {}

    /**
     * The notification.
     *
     * @param  NotificationEntry  $notificationKey  The notification the path named.
     */
    public function __invoke(NotificationEntry $notificationKey): Notification
    {
        return Notification::of($notificationKey, $this->wordings->wordingsOf($notificationKey), $this->wordings->sharedPlacesOf($notificationKey));
    }
}
