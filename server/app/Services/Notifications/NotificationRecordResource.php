<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\NotificationSwitches;
use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Messages\ReadNotification;
use App\Http\Resources\Messages\Notification;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Notifications\NotificationEntry;

/**
 * A notification as its read gives it, built again under the lock every change of it takes
 * ({@see NotificationWordings::lockToChange()}), for the check of a write's `If-Match` (docs/design.md API-26,
 * MSG-2): what {@see ReadNotification} answers, and nothing to a caller without the permission the read
 * declares ({@see ReadPermission}), who so drew no version.
 */
final readonly class NotificationRecordResource implements PathRecordResource
{
    /** The path parameter that names a notification. */
    public const string PARAMETER = 'notificationKey';

    /**
     * @param  NotificationWordings  $wordings  Its lock, wordings and destinations.
     * @param  NotificationRoles  $roles  The roles it tells.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     * @param  NotificationSwitches  $switches  Whether it is on.
     */
    public function __construct(
        private NotificationWordings $wordings,
        private NotificationRoles $roles,
        private ReadPermission $reads,
        private NotificationSwitches $switches,
    ) {}

    /**
     * Take the notification's lock, and answer it as its read would; nothing where the read would refuse the
     * caller.
     *
     * @param  ResolvedPath  $path  The path's records, the notification among them.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \RuntimeException When another change of it holds the lock past the wait.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?Notification
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof NotificationEntry || ! $this->reads->isGranted($caller, ReadNotification::class)) {
            return null;
        }
        if (! $this->wordings->lockToChange($named)) {
            throw new \RuntimeException('Another change of this notification held its lock past the wait.');
        }

        return Notification::read($named, $this->roles, $this->wordings, $this->switches);
    }
}
