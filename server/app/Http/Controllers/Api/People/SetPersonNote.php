<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Http\Requests\People\SetPersonNoteRequest;
use App\Http\Resources\People\PersonNote;
use App\Models\People\Person;
use App\Services\People\PersonNotes;
use App\Support\Refusal;

/**
 * Set an admin's note on a person whole (docs/design.md ADM-2), from the Save of the person's page in the admin
 * screens: the text in place of the one before, and null for none. Only a holder of the note's permission sets
 * it, and every change is in the audit trail; the same text sent again changes nothing.
 */
final readonly class SetPersonNote
{
    /**
     * @param  PersonNotes  $notes  The notes.
     */
    public function __construct(private PersonNotes $notes) {}

    /**
     * Set it.
     *
     * @param  SetPersonNoteRequest  $request  The note.
     * @param  Person  $personId  The person the path named.
     * @return PersonNote|Refusal A refusal with code `notFound` where the person was merged into another while
     *                            the call waited.
     */
    public function __invoke(SetPersonNoteRequest $request, Person $personId): PersonNote|Refusal
    {
        $note = $this->notes->set($personId, $request->text());
        if ($note instanceof Refusal) {
            return $note;
        }

        return PersonNote::of($personId, $note);
    }
}
