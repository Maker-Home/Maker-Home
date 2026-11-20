<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\People\ContactDetailsCharge;
use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\People\ChangePersonDateOfBirthRequest;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\People\ImportCharge;
use App\Support\Refusal;

/**
 * Correct or remove a person's date of birth (docs/design.md AGE-1, PRM-10): under a role's permission only,
 * because the age band follows from it and an age line is a limit nobody lifts for themselves. So a
 * caller's own date of birth is refused with `ownRecord`, whatever they hold: another admin changes it
 * (PRM-7, PRM-10). An integration key is refused its maker's own the same way, read where the maker was
 * merged into another record. Refused too while the import source is in charge of the person's details (MIG-25).
 * A caller who is not shown the person's age is refused it as `malformed`: a write takes only the fields its
 * caller is given (API-26).
 */
final readonly class ChangePersonDateOfBirth
{
    /**
     * @param  PersonRecords  $people  Corrects the record.
     * @param  ContactDetailsCharge  $charge  Whether the import source is in charge.
     * @param  PersonViews  $views  Reads what the answer says.
     * @param  ActedByCaller  $actors  Who the caller acts as: its person, or an integration key.
     * @param  ResponsiblePerson  $responsible  The maker of an integration key that calls.
     * @param  PermissionAnswer  $permissions  Whether the caller is shown the person's age.
     */
    public function __construct(
        private PersonRecords $people,
        private ContactDetailsCharge $charge,
        private PersonViews $views,
        private ActedByCaller $actors,
        private ResponsiblePerson $responsible,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Correct it.
     *
     * @param  ChangePersonDateOfBirthRequest  $request  The corrected value.
     * @param  PersonRecord  $personId  The person the path named.
     * @return Person|Refusal A refusal with code `ownRecord` for the caller's own record, or the record of the maker of the integration key that calls, or
     *                        `inChargeElsewhere` while the import source keeps the details; `malformed` for a
     *                        caller not shown the person's age.
     */
    public function __invoke(ChangePersonDateOfBirthRequest $request, PersonRecord $personId): Person|Refusal
    {
        $caller = Caller::of($request);
        if (! in_array(VisibilityClass::Age, $this->permissions->visibleClasses($caller, $personId->publicId()), true)) {
            return StandardRefusals::malformed(['dateOfBirth' => 'You are not shown this person\'s age, so you cannot set it.']);
        }
        $by = $caller->personId === null ? $this->actors->of($caller) : null;
        // A key acts within its maker's authority, so it changes neither its maker's own date of birth.
        if ($caller->personId?->value === $personId->public_id || ($by !== null && $by->isKey() && $this->responsible->is($by, $personId->id))) {
            return new Refusal(RefusalCode::OwnRecord, 'You cannot change your own date of birth. Another admin does.', 'The path names the caller\'s own record, and nobody changes their own date of birth (PRM-10).');
        }
        if ($this->charge->isInChargeElsewhere($personId)) {
            return ImportCharge::refusal();
        }

        return Person::of($this->views->of($this->people->correctDateOfBirth($personId, $request->dateOfBirth()), Caller::of($request)));
    }
}
