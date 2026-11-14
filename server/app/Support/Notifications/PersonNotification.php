<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Contracts\Permissions\RecordOfPerson;
use App\Models\People\Person;

/**
 * A notification of the catalogue as one person has it (docs/design.md NTF-3): what a path that names a
 * person and then a notification resolves the notification to, so the permission function finds the
 * caller's relationship to the person the choice belongs to, as it does for any record of a person.
 */
final readonly class PersonNotification implements RecordOfPerson
{
    /**
     * @param  Person  $person  The person whose it is.
     * @param  NotificationEntry  $entry  The notification.
     */
    public function __construct(
        public Person $person,
        public NotificationEntry $entry,
    ) {}

    /**
     * The row key of the person whose it is.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person->id;
    }
}
