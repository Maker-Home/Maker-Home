<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Contracts\Notifications\NotificationSwitches;
use App\Enums\Notifications\NotificationGroup;
use App\Http\Resources\Messages\NotificationGroupChange;
use App\Support\Refusal;

/**
 * Turn every notification of a group off for the whole organization at once (docs/design.md NTF-1, MIG-42),
 * with a recent reauthentication: a group is a shortcut over the notifications in it that have a switch. One
 * that is always enabled is left as it is, and so is one already off. A key that names no group is not found.
 */
final readonly class DisableNotificationGroup
{
    /**
     * @param  NotificationSwitches  $switches  Turns them.
     */
    public function __construct(
        private NotificationSwitches $switches,
    ) {}

    /**
     * Turn them off, and answer how many changed.
     *
     * @param  NotificationGroup  $notificationGroupKey  The group the path named.
     * @return NotificationGroupChange|Refusal A refusal with code `unavailable` while another change of one of
     *                                         them is still being saved.
     */
    public function __invoke(NotificationGroup $notificationGroupKey): NotificationGroupChange|Refusal
    {
        $changed = $this->switches->setGroup($notificationGroupKey, false);

        return $changed instanceof Refusal ? $changed : new NotificationGroupChange($changed);
    }
}
