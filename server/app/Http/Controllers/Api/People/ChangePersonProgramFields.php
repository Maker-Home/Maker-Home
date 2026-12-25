<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\Authorizer;
use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\Permissions\ProgramFieldDecider;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Programs\InstructorEditableField;
use App\Http\Requests\People\ChangePersonProgramFieldsRequest;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\People\PersonViews;
use App\Services\People\ProgramFieldSets;
use App\Services\Programs\Programs;
use App\Support\Api\Caller;
use App\Support\People\ImportCharge;
use App\Support\Permissions\ProgramFieldAccess;
use App\Support\Programs\EditableFieldItem;
use App\Support\Refusal;

/**
 * Change a student's fields through their program (EVT-1, MEM-13, AGE-1, PRM-5): the date of
 * birth, the emergency contact and values of the organization's fields, each only where the program named
 * lists it and the caller may set it for the person: as their instructor, the person their student through
 * it and the caller holding members.programField.edit within it, or by the field's own set for every person,
 * as the one decider answers ({@see ProgramFieldDecider::getTakenAccess()}), the answer the person's read
 * gives for the program. Each is set through its own set's
 * service and rules, and audited as that field's change, naming the program, whoever sets it. Nobody sets their own: the
 * decider gives nothing for the caller's own record, so it is refused as a field not theirs to set. A set
 * equal to the value stored is taken and kept in the person's history as a set with no difference. A
 * person the caller may not see is refused before this is reached (SEC-10).
 */
final readonly class ChangePersonProgramFields
{
    /**
     * @param  ProgramFieldDecider  $decider  Which fields the caller may set of the person through the program.
     * @param  ProgramFieldSets  $sets  Sets them.
     * @param  ContactDetailsOwnership  $charge  Whether the import source is in charge of the person's details.
     * @param  Authorizer  $permissions  The classes of the person's fields the caller sees.
     * @param  PersonViews  $views  Reads what the answer says.
     * @param  Programs  $programs  The program named.
     */
    public function __construct(
        private ProgramFieldDecider $decider,
        private ProgramFieldSets $sets,
        private ContactDetailsOwnership $charge,
        private Authorizer $permissions,
        private PersonViews $views,
        private Programs $programs,
    ) {}

    /**
     * Set them.
     *
     * @param  ChangePersonProgramFieldsRequest  $request  The program and the fields.
     * @param  PersonRecord  $personId  The person the path names.
     * @return Person|Refusal A refusal with code `permissionMissing` naming members.programField.edit for a
     *                        field the program does not list, a person who is not the caller's student
     *                        through it, a program not theirs, or the caller's own record;
     *                        `inChargeElsewhere` for a date of birth while the import source keeps the
     *                        details; `invalidArgument` for a value of a field not in use or named twice.
     */
    public function __invoke(ChangePersonProgramFieldsRequest $request, PersonRecord $personId): Person|Refusal
    {
        $caller = Caller::of($request);
        $program = $this->programs->record($request->program());
        $sent = [];
        if ($request->setsDateOfBirth()) {
            $sent['dateOfBirth'] = new EditableFieldItem(InstructorEditableField::DateOfBirth);
        }
        if ($request->setsEmergencyContact()) {
            $sent['emergencyContact'] = new EditableFieldItem(InstructorEditableField::EmergencyContact);
        }
        foreach ($request->profileFieldValues() as $index => $value) {
            $sent["profileFields.{$index}.fieldKey"] = new EditableFieldItem(InstructorEditableField::ProfileField, $value->fieldKey);
        }
        $authorization = $program === null ? ProgramFieldAccess::none() : $this->decider->getTakenAccess($caller, $personId, $program, array_values($sent));
        $refused = [];
        foreach ($sent as $field => $item) {
            if (! $authorization->isItemGranted($item)) {
                $refused[$field] = 'Your program does not let you set this field for this person.';
            }
        }
        // A program that gives the caller none of what was sent, for this person, is refused as a program of none, so the
        // answer never tells a program the caller does not teach in from one that is not there.
        if ($sent !== [] && count($refused) === count($sent)) {
            $program = null;
        }
        if ($program === null || $refused !== []) {
            return new Refusal(
                RefusalCode::PermissionMissing,
                'You can only set the fields your program lists, for the people you teach in it.',
                'The caller does not hold '.Permission::MembersProgramFieldEdit->value.' within the program named for this person and each field sent.',
                $program === null ? ['program' => 'You do not teach this person in this program.'] : $refused,
                permission: Permission::MembersProgramFieldEdit,
            );
        }
        if ($request->setsDateOfBirth() && $this->charge->isManagedExternally($personId)) {
            return ImportCharge::refusal();
        }
        $set = $this->sets->set(
            $personId,
            $request->setsDateOfBirth(),
            $request->dateOfBirth(),
            $request->setsEmergencyContact(),
            $request->emergencyContact(),
            $request->profileFieldValues(),
            $this->permissions->visibleClasses($caller, $personId->publicId()),
            $authorization->profileFieldKeys(),
        );

        return $set instanceof Refusal ? $set : Person::of($this->views->of($set, $caller));
    }
}
