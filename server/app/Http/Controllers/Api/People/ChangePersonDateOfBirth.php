<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\People\ContactDetailsCharge;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\People\ChangePersonDateOfBirthRequest;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\People\ImportCharge;
use App\Support\Refusal;

/**
 * Correct or remove a person's date of birth (docs/design.md AGE-1, PRM-10): under a role's permission only,
 * because the age band follows from it and an age line is a limit nobody lifts for themselves. So a
 * caller's own date of birth is refused with `ownRecord`, whatever they hold: another admin changes it
 * (PRM-7, PRM-10). Refused too while the import source is in charge of the person's details (MIG-25).
 */
final readonly class ChangePersonDateOfBirth
{
    /**
     * @param  PersonRecords  $people  Corrects the record.
     * @param  ContactDetailsCharge  $charge  Whether the import source is in charge.
     * @param  PersonViews  $views  Reads what the answer says.
     */
    public function __construct(
        private PersonRecords $people,
        private ContactDetailsCharge $charge,
        private PersonViews $views,
    ) {}

    /**
     * Correct it.
     *
     * @param  ChangePersonDateOfBirthRequest  $request  The corrected value.
     * @param  PersonRecord  $personId  The person the path named.
     * @return Person|Refusal A refusal with code `ownRecord` for the caller's own record, or
     *                        `inChargeElsewhere` while the import source keeps the details.
     */
    public function __invoke(ChangePersonDateOfBirthRequest $request, PersonRecord $personId): Person|Refusal
    {
        if (Caller::of($request)->personId?->value === $personId->public_id) {
            return new Refusal(RefusalCode::OwnRecord, 'You cannot change your own date of birth. Another admin does.', 'The path names the caller\'s own record, and nobody changes their own date of birth (PRM-10).');
        }
        if ($this->charge->isInChargeElsewhere($personId)) {
            return ImportCharge::refusal();
        }

        return Person::of($this->views->of($this->people->correctDateOfBirth($personId, $request->dateOfBirth()), Caller::of($request)));
    }
}
