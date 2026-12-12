<?php

declare(strict_types=1);

namespace App\Contracts\PeopleSets;

use App\Models\People\Person;

/**
 * A set of people with a second, longer reading for a record that is read while what the set follows can
 * still be renewed (docs/design.md CNT-7, CERT-6, CERT-7): the holders of a certification read its document
 * while their holding is current, due for renewal or expired, and not once it has lapsed or been revoked.
 * Its plain reading ({@see PeopleSet}) stays what every other record, list and channel asks.
 */
interface PeopleSetWhileRenewable extends PeopleSet
{
    /**
     * Whether a person is in the set at a moment, read while what it follows can still be renewed.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $recordId  The public id of the record the set names.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public function containsWhileRenewable(Person $person, ?string $recordId, \DateTimeImmutable $at): bool;

    /**
     * Everyone in the set now, read while what it follows can still be renewed, in the order they were
     * first recorded. A person merged into another is never listed.
     *
     * @param  ?string  $recordId  The public id of the record the set names.
     * @return list<Person>
     */
    public function listPeopleWhileRenewable(?string $recordId): array;
}
