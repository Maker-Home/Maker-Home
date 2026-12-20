<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Contracts\Notifications\NotificationSwitches;
use App\Http\Requests\Messages\ChangeNotificationRequest;
use App\Http\Resources\Messages\Notification;
use App\Services\Notifications\NotificationRoles;
use App\Services\Notifications\NotificationWordings;
use App\Support\Notifications\NotificationEntry;
use App\Support\Refusal;

/**
 * Change a notification's long version, its short version or both, and the destinations it is posted
 * to (docs/design.md NTF-1, SLK-5, SLK-9, D201), with a recent reauthentication. A version is taken only by a
 * notification with a channel that carries it. A notice to a starting role keeps every value its default
 * names, in each version (NTF-5). Nothing personal is addressed to a destination: a notification that
 * tells people takes none.
 */
final readonly class ChangeNotification
{
    /**
     * @param  NotificationWordings  $wordings  The wording and the destinations.
     * @param  NotificationRoles  $roles  The roles it tells.
     * @param  NotificationSwitches  $switches  Whether it is on.
     */
    public function __construct(
        private NotificationWordings $wordings,
        private NotificationRoles $roles,
        private NotificationSwitches $switches,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeNotificationRequest  $request  The versions and the places.
     * @param  NotificationEntry  $notificationKey  The notification the path named.
     * @return Notification|Refusal A refusal with code `invalidArgument` for wording the notification cannot
     *                              take or a destination for one that tells people;
     *                              `wordingDropsParameter` for a notice to a starting role whose wording
     *                              leaves out a value its default names; `unknownReference` for a place
     *                              at no transport that posts to one.
     */
    public function __invoke(ChangeNotificationRequest $request, NotificationEntry $notificationKey): Notification|Refusal
    {
        $changed = $this->wordings->change($notificationKey, $request->wordings(), $request->destinations());
        if ($changed instanceof Refusal) {
            return $changed;
        }

        return Notification::read($notificationKey, $this->roles, $this->wordings, $this->switches);
    }
}
