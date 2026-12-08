<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Http\Resources\People\PersonNote;
use App\Models\People\Person;
use App\Services\People\PersonNotes;

/**
 * Read an admin's note on a person (docs/design.md ADM-2): the free text admins keep for their own work, read by
 * the person's page in the admin screens. Only a holder of the note's permission reads it, on any person, their
 * own record included; no relationship gives it, so the person is never given their own note.
 */
final readonly class ReadPersonNote
{
    /**
     * @param  PersonNotes  $notes  The notes.
     */
    public function __construct(private PersonNotes $notes) {}

    /**
     * Read it.
     *
     * @param  Person  $personId  The person the path named.
     */
    public function __invoke(Person $personId): PersonNote
    {
        return PersonNote::read($personId, $this->notes);
    }
}
