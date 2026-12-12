<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\Authorizer;
use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\PersonRepository;
use App\Contracts\Permissions\RecordAuthorization;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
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
 * Change a person's names, contact details and emergency contact (docs/design.md MEM-13, PRM-15): the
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
     */
    public function __construct(
        private PersonRepository $people,
        private ContactDetailsOwnership $charge,
        private PersonViews $views,
        private RecordAuthorization $authorization,
        private Authorizer $permissions,
        private ActedByCaller $actors,
        private ResponsiblePerson $responsible,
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
     *                        the person's age.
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
        if (($request->changesLegalName() || $change->changesEmail || $change->changesPhone || $change->changesStatedAge) && $this->charge->isManagedExternally($personId)) {
            return ImportCharge::refusal();
        }

        $changed = $this->people->updateDetails($personId, $change);
        if ($changed instanceof Refusal) {
            return $changed;
        }

        return Person::of($this->views->of($changed, $caller));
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
