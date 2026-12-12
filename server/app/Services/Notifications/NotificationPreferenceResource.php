<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Messages\ListPersonNotificationPreferences;
use App\Http\Resources\Messages\NotificationPreference;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Notifications\PersonNotification;

/**
 * A person's choice of one notification as the list of their choices gives it, built again under the lock every
 * write of their choices takes ({@see NotificationPreferenceRepository::lock()}), for the check of a write's
 * `If-Match` (docs/design.md API-26, NTF-3). It has no read of its own, so it is the list's row, registered under
 * its type, `notificationPreference`, and found by the person and the notification the path names: what
 * {@see ListPersonNotificationPreferences} answers for that notification, and nothing to a caller the list's
 * permission does not reach for that person ({@see ReadPermission}), who so drew no version.
 */
final readonly class NotificationPreferenceResource implements PathRecordResource
{
    /** The name a write of a person's choice of a notification declares its `If-Match` of. */
    public const string NAME = 'notificationPreference';

    /**
     * @param  NotificationPreferenceRepository  $repository  The lock and the person's choice.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the list declares, for the person.
     */
    public function __construct(
        private NotificationPreferenceRepository $repository,
        private ReadPermission $reads,
    ) {}

    /**
     * Take the lock of the person's choices, and answer the choice as the list's row would; nothing where the
     * list would refuse the caller.
     *
     * @param  ResolvedPath  $path  The path's records, the person and the notification among them.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \RuntimeException When another write of the person's choices holds the lock past the wait.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?NotificationPreference
    {
        $person = $path->records['personId'] ?? null;
        $notification = $path->records['notificationKey'] ?? null;
        if (! $person instanceof Person || ! $notification instanceof PersonNotification || ! $this->reads->isGrantedFor($caller, ListPersonNotificationPreferences::class, $person)) {
            return null;
        }
        $this->repository->lock($person);

        return NotificationPreference::of($person->publicId(), $notification->entry, $this->repository->choiceOf($person, $notification->entry));
    }
}
