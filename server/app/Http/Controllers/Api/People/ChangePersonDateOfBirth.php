<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\Authorizer;
use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\PlanChildren;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\StatedAge;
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
 * Set a person's date of birth (docs/design.md AGE-1, PRM-10). Another person's is corrected or removed under a
 * role's permission only, because the age band follows from it and an age line is a limit nobody lifts for
 * themselves. The person gives their own once, where none is on record, and nobody gives it for them: it is
 * built in for the person alone. On their own record a removal is refused `ownRecord`, the same day again is
 * answered as it stands, another day is refused `ownRecord`, and, under the person's lock, a day outside the age
 * band a plan added them in, on the place's first day, is refused `ageBandMismatch`, and so is one that makes
 * them an adult today where the record holds them a child (a child's band on the place, or a guardian on
 * record); one on the other side of 18 from a saved age is refused `dateOfBirthConflict`, whatever they hold: another admin changes it (PRM-7, PRM-10). An integration key is
 * refused its maker's own with `ownRecord`, read where the maker was merged into another record: a key is not
 * the person. Refused too while the import source is in charge of the person's details (MIG-25). A caller who
 * is not shown the person's age is refused it as `invalidArgument`: a write takes only the fields its caller is given
 * (API-26).
 */
final readonly class ChangePersonDateOfBirth
{
    /**
     * @param  PersonRepository  $people  Corrects the record.
     * @param  ContactDetailsOwnership  $charge  Whether the import source is in charge.
     * @param  PersonViews  $views  Reads what the answer says.
     * @param  ActedByCaller  $actors  Who the caller acts as: its person, or an integration key.
     * @param  ResponsiblePerson  $responsible  The maker of an integration key that calls.
     * @param  Authorizer  $permissions  Whether the caller is shown the person's age.
     * @param  PlanChildren  $plans  The age band a plan added the person in.
     * @param  PersonAges  $ages  Which side of 18 a day puts the person.
     * @param  GuardianshipRepository  $guardians  Whether a guardian is on record for the person.
     */
    public function __construct(
        private PersonRepository $people,
        private ContactDetailsOwnership $charge,
        private PersonViews $views,
        private ActedByCaller $actors,
        private ResponsiblePerson $responsible,
        private Authorizer $permissions,
        private PlanChildren $plans,
        private PersonAges $ages,
        private GuardianshipRepository $guardians,
    ) {}

    /**
     * Set it.
     *
     * @param  ChangePersonDateOfBirthRequest  $request  The value.
     * @param  PersonRecord  $personId  The person the path named.
     * @return Person|Refusal A refusal with code `ownRecord` for a removal or a change of the caller's own, or the record of the maker of the integration key that calls;
     *                        `inChargeElsewhere` while the import source keeps the details; `ageBandMismatch` or
     *                        `dateOfBirthConflict` for a day of the caller's own that their plan's age band or
     *                        their saved age refuses; `invalidArgument` for a caller not shown the person's age.
     */
    public function __invoke(ChangePersonDateOfBirthRequest $request, PersonRecord $personId): Person|Refusal
    {
        $caller = Caller::of($request);
        if (! in_array(VisibilityClass::Private, $this->permissions->visibleClasses($caller, $personId->publicId()), true)) {
            return StandardRefusals::invalidArgument(['dateOfBirth' => 'You are not shown this person\'s age, so you cannot set it.']);
        }
        if ($caller->personId?->value === $personId->public_id) {
            return $this->giveOwn($personId, $request->dateOfBirth(), $caller);
        }
        $by = $caller->personId === null ? $this->actors->of($caller) : null;
        // A key acts within its maker's authority, and is not the person, so it gives or changes neither its maker's own date of birth.
        if ($by !== null && $by->isKey() && $this->responsible->is($by, $personId->id)) {
            return new Refusal(RefusalCode::OwnRecord, 'You cannot change your own date of birth. Another admin does.', 'The path names the caller\'s own record, and nobody changes their own date of birth (PRM-10).');
        }
        if ($this->charge->isManagedExternally($personId)) {
            return ImportCharge::refusal();
        }

        return Person::of($this->views->of($this->people->correctDateOfBirth($personId, $request->dateOfBirth()), Caller::of($request)));
    }

    /**
     * The person's own date of birth, given once where none is on record: each check after the removal is
     * asked again under the person's lock.
     *
     * @param  PersonRecord  $person  The caller's own person.
     * @param  ?\DateTimeImmutable  $dateOfBirth  The day they give; null for a removal.
     * @param  Caller  $caller  The caller, the person themselves.
     */
    private function giveOwn(PersonRecord $person, ?\DateTimeImmutable $dateOfBirth, Caller $caller): Person|Refusal
    {
        if ($dateOfBirth === null) {
            return new Refusal(RefusalCode::OwnRecord, 'You can\'t remove your own date of birth. An admin can.', 'Nobody removes their own date of birth (PRM-10).', ['dateOfBirth' => 'Give your date of birth.']);
        }
        $given = $this->people->setOwnDateOfBirth($person, $dateOfBirth, function (PersonRecord $held) use ($dateOfBirth): ?Refusal {
            if ($this->charge->isManagedExternally($held)) {
                return ImportCharge::refusal();
            }
            if ($this->plans->isOutsideAddedBand($held, $dateOfBirth)) {
                return new Refusal(RefusalCode::AgeBandMismatch, 'That date of birth doesn\'t match the age group you were added to your plan in. Ask an admin to add your date of birth.', 'The age on the first day of the place falls outside the age band it was added in (MEM-2, PRM-10).', ['dateOfBirth' => 'Not in the age group you were added to your plan in.']);
            }
            // A record that says child, by a child's age band on the place or a guardian on record, is not typed into an adult's.
            $adultToday = $this->ages->isKnownAdult(new PersonRecord(['date_of_birth' => $dateOfBirth->format('Y-m-d')]));
            if ($adultToday && ($this->plans->isAddedAsChild($held) || $this->guardians->hasGuardianOnRecord($held))) {
                return new Refusal(RefusalCode::AgeBandMismatch, 'That date of birth doesn\'t match your record. Ask an admin to add your date of birth.', 'The date makes an adult today a person the record holds to be a child: added in a child\'s age band, or with a guardian on record (MEM-2, PRM-10).', ['dateOfBirth' => 'Not the age on your record.']);
            }
            $stated = $held->statedAge();
            if ($stated !== null && $adultToday !== ($stated === StatedAge::Adult)) {
                return new Refusal(RefusalCode::DateOfBirthConflict, 'That date of birth doesn\'t match the age on your record. Ask an admin to add your date of birth.', 'The date of birth puts the person on the other side of 18 from the age saved on their record (AGE-1, PRM-10).', ['dateOfBirth' => 'Not the age on your record.']);
            }

            return null;
        });

        return $given instanceof Refusal ? $given : Person::of($this->views->of($given, $caller));
    }
}
