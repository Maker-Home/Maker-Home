<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\PathRecordResolver;
use App\Enums\Notifications\Audience;
use App\Models\People\Person;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\PersonNotification;

/**
 * Resolves `notificationKey` in a path (docs/design.md NTF-1, NTF-3): a notification of the catalogue, by
 * its key. After a person in the path it is that notification as the person has it, a record of theirs,
 * so a person reaches their own choice of it; only a notification that tells people one by one is had by
 * a person, and one to a shared place is not found there, nor is a notice to a role the person is not told
 * ({@see NotificationRoles::toldTo()}), as the list of their choices does not give it. A key nothing declares
 * is not found.
 */
final readonly class NotificationPathResolver implements PathRecordResolver
{
    /**
     * @param  NotificationCatalogue  $catalogue  The notifications.
     * @param  NotificationRoles  $roles  Which notices to a role the person is told.
     */
    public function __construct(
        private NotificationCatalogue $catalogue,
        private NotificationRoles $roles,
    ) {}

    /**
     * The notification a key names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The person, where one comes before it in the path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): NotificationEntry|PersonNotification|null
    {
        $entry = $this->catalogue->find($value);
        $person = $resolvedBefore['personId'] ?? null;
        if ($entry === null || ! $person instanceof Person) {
            return $entry;
        }

        if (! $entry->audience->isPersonal() || ($entry->audience === Audience::Role && ! ($this->roles->toldTo($person))($entry))) {
            return null;
        }

        return new PersonNotification($person, $entry);
    }

    /**
     * None: it reads the record before it only to join its own to it, so its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
