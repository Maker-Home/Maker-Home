<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\PossibleDuplicates;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\People\CreatePersonRequest;
use App\Http\Resources\People\CreatedPerson;
use App\Http\Resources\People\Person;
use App\Http\Resources\Reference;
use App\Models\People\Person as PersonRecord;
use App\Services\People\PersonNotes;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\People\PossibleDuplicate;
use App\Support\Refusal;

/**
 * Start a new person's record, with no sign-in (docs/design.md MEM-1, MEM-14, MEM-20). The answer warns
 * of the people already on record whom the new person looks like, and merging is an admin's choice. It takes
 * what a change of the person takes, and the note admins keep on them (ADM-2), each under the permission
 * its own change asks for the person just made: an age saved, where no date of birth is known, under
 * `members.dateOfBirth.edit` (AGR-8, PRM-10), and the note under `members.personNote.edit`. A refusal of
 * either is answered after the person is made, and the operation's transaction takes the person back.
 */
final readonly class CreatePerson
{
    /**
     * @param  PersonRepository  $people  Makes the person.
     * @param  PossibleDuplicates  $duplicates  Whom they look like.
     * @param  PersonViews  $views  Reads what the answer says.
     * @param  Authorizer  $permissions  Whether the caller may save an age or a note on the person made.
     * @param  PersonNotes  $notes  Writes the note.
     */
    public function __construct(
        private PersonRepository $people,
        private PossibleDuplicates $duplicates,
        private PersonViews $views,
        private Authorizer $permissions,
        private PersonNotes $notes,
    ) {}

    /**
     * Make the person.
     *
     * @param  CreatePersonRequest  $request  The name and the details.
     * @return CreatedPerson|Refusal A refusal with code `dateOfBirthOnRecord` for an age saved beside a date of
     *                               birth, and `permissionMissing` for an age saved or a note by a caller who may
     *                               not set it for the person made, and `invalidArgument` for an age saved by a caller
     *                               not shown it; nothing is made where it refuses.
     */
    public function __invoke(CreatePersonRequest $request): CreatedPerson|Refusal
    {
        $caller = Caller::of($request);
        $details = $request->newPerson();
        if ($details->statedAge !== null && $details->dateOfBirth !== null) {
            return new Refusal(RefusalCode::DateOfBirthOnRecord, 'Give a date of birth or an age, not both: the age is worked out from the date of birth.', 'An age was sent beside a date of birth.', ['statedAge' => 'The date of birth is given.']);
        }
        $person = $this->people->create($details);
        foreach ([[Permission::MembersDateOfBirthEdit, $details->statedAge !== null], [Permission::MembersPersonNoteEdit, $request->note() !== null]] as [$permission, $asked]) {
            $allowed = $asked ? $this->permissions->checkRecord($caller, $permission, $person) : true;
            if ($allowed !== true) {
                return $allowed->code === RefusalCode::SecondFactorNeeded ? $allowed : StandardRefusals::permissionMissing($permission);
            }
        }
        // A write takes only the fields its caller is given (API-26): an age only from a caller shown it, as a change asks.
        if ($details->statedAge !== null && ! in_array(VisibilityClass::Private, $this->permissions->visibleClasses($caller, $person->publicId()), true)) {
            return StandardRefusals::invalidArgument(['statedAge' => 'You are not shown this person\'s age, so you cannot save it.']);
        }
        $note = $request->note();
        if ($note !== null) {
            $set = $this->notes->set($person, $note);
            if ($set instanceof Refusal) {
                return $set;
            }
        }
        $alike = array_map(static fn (PossibleDuplicate $duplicate): PersonRecord => $duplicate->person, $this->duplicates->list($person));

        return new CreatedPerson(
            Person::of($this->views->of($person, $caller)),
            array_map(Reference::of(...), $this->views->reachable($alike, $caller)),
        );
    }
}
