<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;

/**
 * Whether the import source is still in charge of a person's details (docs/design.md MIG-25): while it
 * is, the fields the import brings, their name, date of birth, email address and phone number, are
 * read-only here. A postal address and an emergency contact, which it never brings, are not. The imports part knows which
 * people the source still keeps and binds this; until it does, none is.
 */
interface ContactDetailsOwnership
{
    /**
     * Whether the import source is in charge of the person's details.
     *
     * @param  Person  $person  The person.
     */
    public function isManagedExternally(Person $person): bool;

    /**
     * When the import source last brought the person's details (MIG-29): the end of the last run of a
     * source in charge of them that read them, a run of the whole source or one that brought this person
     * up to date. A dry run brought nothing.
     *
     * @param  Person  $person  The person.
     * @return ?\DateTimeImmutable Null while no import source is in charge of them, or none has brought them yet.
     */
    public function getLastImportedAt(Person $person): ?\DateTimeImmutable;

    /**
     * Of some people, those the import source is in charge of, each with when it last brought them, as
     * {@see isManagedExternally()} and {@see getLastImportedAt()} answer for one, in a fixed number of reads.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, ?\DateTimeImmutable> By the row keys of those it is in charge of; null where it has not brought them yet.
     */
    public function getManagedExternallyByPerson(array $people): array;
}
