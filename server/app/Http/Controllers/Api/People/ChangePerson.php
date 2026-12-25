<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\Authorizer;
use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\PlanChildren;
use App\Contracts\Permissions\RecordAuthorization;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\StatedAge;
use App\Http\Requests\People\ChangePersonRequest;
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
 * Change a person's names, contact details and emergency contact (MEM-13, PRM-15): the
 * person changes their own, a guardian keeps their child's up to date, and an admin changes anyone's, as
 * the permission function says. The legal name is changed here by the person, a guardian, or an admin who
 * may also correct that person's record (`members.legalName.edit`), until an ID check accepts it: then
 * nobody changes it here (MEM-13). Only the fields sent change, and the display name follows a new legal
 * name while the two were the same. While the import source is in charge of the person's details, a
 * change of a field the import brings, the legal name, the email address or the phone number, is
 * refused; the display name, a postal address and an emergency contact, which the import never brings,
 * are entered here (MIG-25). The age saved where no date of birth is known is changed here too, under the
 * permission that changes a date of birth (`members.dateOfBirth.edit`) and its rules: never on the caller's
 * own record, nor while the import source is in charge, nor beside a date of birth (AGR-8, MEM-22, PRM-10).
 *
 * The date of birth is set here too, before the rest, so an age saved in the same call is held to it (AGE-1,
 * PRM-10). Another person's is corrected or removed under `members.dateOfBirth.edit` for that record only,
 * because the age band follows from it and an age line is a limit nobody lifts for themselves. The person
 * gives their own once, where none is on record, under its mine twin, and nobody gives it for them. On their
 * own record a removal is refused `ownRecord`, the same day again is answered as it stands, another day is
 * refused `ownRecord`, and, under the person's lock, a day outside the age band a plan added them in, on the
 * place's first day, is refused `ageBandMismatch`, and so is one that makes them an adult today where the
 * record holds them a child (a child's band on the place, or a guardian on record); one on the other side of
 * 18 from a saved age is refused `dateOfBirthConflict`, whatever they hold: another admin changes it (PRM-7,
 * PRM-10). An integration key is refused its maker's own with `ownRecord`: a key is not the person. A caller
 * who is not shown the person's age is refused it as `invalidArgument`: a write takes only the fields its
 * caller is given (API-26).
 */
final readonly class ChangePerson
{
    /**
     * @param  PersonRepository  $people  Changes the details.
     * @param  ContactDetailsOwnership  $charge  Whether the import source is in charge.
     * @param  PersonViews  $views  Reads what the answer says.
     * @param  RecordAuthorization  $authorization  Whether the caller is the person or a guardian.
     * @param  Authorizer  $permissions  Whether anyone else may correct the person's record.
     * @param  ActedByCaller  $actors  Who the caller acts as: its person, or an integration key.
     * @param  ResponsiblePerson  $responsible  The maker of an integration key that calls.
     * @param  PlanChildren  $plans  The age band a plan added the person in.
     * @param  PersonAges  $ages  Which side of 18 a day puts the person.
     * @param  GuardianshipRepository  $guardians  Whether a guardian is on record for the person.
     */
    public function __construct(
        private PersonRepository $people,
        private ContactDetailsOwnership $charge,
        private PersonViews $views,
        private RecordAuthorization $authorization,
        private Authorizer $permissions,
        private ActedByCaller $actors,
        private ResponsiblePerson $responsible,
        private PlanChildren $plans,
        private PersonAges $ages,
        private GuardianshipRepository $guardians,
    ) {}

    /**
     * Change the details.
     *
     * @param  ChangePersonRequest  $request  What to change.
     * @param  PersonRecord  $personId  The person the path named.
     * @return Person|Refusal A refusal with code `permissionMissing` for a change of the legal name by a
     *                        caller who is neither the person nor a guardian and may not correct the
     *                        record; `secondFactorNeeded` where only their powers are not live;
     *                        `inChargeElsewhere` for a change of the legal name, the email address or the
     *                        phone number while the import source keeps the details; `legalNameLocked`
     *                        for a legal name other than the one an ID check accepted, which only an
     *                        admin changes, by setPersonLegalName; for an age saved, `permissionMissing`
     *                        for a caller who may not correct the record, `ownRecord` for their own,
     *                        `inChargeElsewhere`, `dateOfBirthOnRecord`, and `unavailable` while its
     *                        migration is pending; `invalidArgument` for an age saved by a caller not shown
     *                        the person's age; for a date of birth, `permissionMissing` for a caller who may
     *                        not set it, `ownRecord` for a removal or a change of the caller's own, or of the
     *                        maker of the integration key that calls, `ageBandMismatch` or
     *                        `dateOfBirthConflict` for a day of the caller's own that their plan's age band or
     *                        their saved age refuses, and `invalidArgument` for a caller not shown the
     *                        person's age.
     */
    public function __invoke(ChangePersonRequest $request, PersonRecord $personId): Person|Refusal
    {
        $caller = Caller::of($request);
        if ($request->changesLegalName()) {
            $allowed = $this->mayChangeLegalName($caller, $personId);
            if ($allowed !== true) {
                return $allowed;
            }
        }
        if ($request->changesStatedAge()) {
            $allowed = $this->mayChangeStatedAge($caller, $personId);
            if ($allowed !== true) {
                return $allowed;
            }
            // A write takes only the fields its caller is given (API-26), asked once the caller may save an age.
            if (! in_array(VisibilityClass::Private, $this->permissions->visibleClasses($caller, $personId->publicId()), true)) {
                return StandardRefusals::invalidArgument(['statedAge' => 'You are not shown this person\'s age, so you cannot save it.']);
            }
        }
        $change = $request->change();
        if (($request->changesLegalName() || $request->changesDateOfBirth() || $change->changesEmail || $change->changesPhone || $change->changesStatedAge) && $this->charge->isManagedExternally($personId)) {
            return ImportCharge::refusal();
        }
        $person = $request->changesDateOfBirth() ? $this->setDateOfBirth($caller, $personId, $request->dateOfBirth()) : $personId;
        if ($person instanceof Refusal) {
            return $person;
        }

        $changed = $this->people->updateDetails($person, $change);
        if ($changed instanceof Refusal) {
            return $changed;
        }

        return Person::of($this->views->of($changed, $caller));
    }

    /**
     * Set the person's date of birth, as the class's words say, before the rest of the change.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PersonRecord  $person  The person the path named.
     * @param  ?\DateTimeImmutable  $dateOfBirth  The day; null removes it.
     * @return PersonRecord|Refusal The person as written; a refusal as {@see __invoke()} lists for a date of birth.
     */
    private function setDateOfBirth(Caller $caller, PersonRecord $person, ?\DateTimeImmutable $dateOfBirth): PersonRecord|Refusal
    {
        $own = $caller->personId?->value === $person->public_id;
        if ($own && $this->authorization->listGrantingRelationships($caller, Permission::MembersDateOfBirthMineEdit, $person) === []) {
            return StandardRefusals::permissionMissing(Permission::MembersDateOfBirthMineEdit);
        }
        $allowed = $own ? true : $this->permissions->checkRecord($caller, Permission::MembersDateOfBirthEdit, $person);
        if ($allowed !== true) {
            return $allowed->code === RefusalCode::SecondFactorNeeded ? $allowed : StandardRefusals::permissionMissing(Permission::MembersDateOfBirthEdit);
        }
        if (! in_array(VisibilityClass::Private, $this->permissions->visibleClasses($caller, $person->publicId()), true)) {
            return StandardRefusals::invalidArgument(['dateOfBirth' => 'You are not shown this person\'s age, so you cannot set it.']);
        }
        if ($own) {
            return $this->giveOwn($person, $dateOfBirth);
        }
        $by = $caller->personId === null ? $this->actors->of($caller) : null;
        // A key acts within its maker's authority, and is not the person, so it gives or changes neither its maker's own date of birth.
        if ($by !== null && $by->isKey() && $this->responsible->is($by, $person->id)) {
            return new Refusal(RefusalCode::OwnRecord, 'You cannot change your own date of birth. Another admin does.', 'The path names the caller\'s own record, and nobody changes their own date of birth (PRM-10).');
        }

        return $this->people->correctDateOfBirth($person, $dateOfBirth);
    }

    /**
     * The person's own date of birth, given once where none is on record: each check after the removal is
     * asked again under the person's lock.
     *
     * @param  PersonRecord  $person  The caller's own person.
     * @param  ?\DateTimeImmutable  $dateOfBirth  The day they give; null for a removal.
     */
    private function giveOwn(PersonRecord $person, ?\DateTimeImmutable $dateOfBirth): PersonRecord|Refusal
    {
        if ($dateOfBirth === null) {
            return new Refusal(RefusalCode::OwnRecord, 'You can\'t remove your own date of birth. An admin can.', 'Nobody removes their own date of birth (PRM-10).', ['dateOfBirth' => 'Give your date of birth.']);
        }

        return $this->people->setOwnDateOfBirth($person, $dateOfBirth, function (PersonRecord $held) use ($dateOfBirth): ?Refusal {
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
    }

    /**
     * Whether the caller may save the age of a person whose date of birth is not known: as a date of birth
     * is changed, by `members.dateOfBirth.edit` for that record, and never on their own (PRM-10), nor by an
     * integration key on its maker's own.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PersonRecord  $person  The person the path named.
     * @return true|Refusal A refusal with code `ownRecord`, `permissionMissing`, or `secondFactorNeeded`
     *                      where only the caller's powers are not live.
     */
    private function mayChangeStatedAge(Caller $caller, PersonRecord $person): true|Refusal
    {
        $correct = $this->permissions->checkRecord($caller, Permission::MembersDateOfBirthEdit, $person);
        if ($correct !== true && $correct->code !== RefusalCode::SecondFactorNeeded) {
            return StandardRefusals::permissionMissing(Permission::MembersDateOfBirthEdit);
        }
        $by = $caller->personId === null ? $this->actors->of($caller) : null;
        // A key acts within its maker's authority, so it saves no age on its maker's own record.
        if ($caller->personId?->value === $person->public_id || ($by !== null && $by->isKey() && $this->responsible->is($by, $person->id))) {
            return new Refusal(RefusalCode::OwnRecord, 'You cannot save your own age. Another admin does.', 'The path names the caller\'s own record, and nobody changes their own age (PRM-10).');
        }

        return $correct;
    }

    /**
     * Whether the caller may change the person's legal name here: the person and a guardian may, as the
     * catalogue row of `members.person.mine.edit` reaches them; anyone else holds `members.legalName.edit`
     * for that record.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PersonRecord  $person  The person the path named.
     * @return true|Refusal A refusal with code `permissionMissing`, or `secondFactorNeeded` where only the
     *                      caller's powers are not live.
     */
    private function mayChangeLegalName(Caller $caller, PersonRecord $person): true|Refusal
    {
        if ($this->authorization->listGrantingRelationships($caller, Permission::MembersPersonMineEdit, $person) !== []) {
            return true;
        }
        $correct = $this->permissions->checkRecord($caller, Permission::MembersLegalNameEdit, $person);
        if ($correct === true || $correct->code === RefusalCode::SecondFactorNeeded) {
            return $correct;
        }

        return StandardRefusals::permissionMissing(Permission::MembersLegalNameEdit);
    }
}
