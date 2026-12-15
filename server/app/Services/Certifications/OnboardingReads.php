<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonRepository;
use App\Contracts\Permissions\StudentAuthorization;
use App\Contracts\Programs\ProgramStudents;
use App\Contracts\Sessions\ProgramInstructorList;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Requirements\Requirement;
use App\Services\Programs\ProgramCertifications;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Api\TokenChoice;
use App\Support\Refusal;

/**
 * Who reads what the onboarding tool grants for a person, and what of it they are shown (docs/design.md MEM-22,
 * MEM-18, CERT-15): the read of a person's requirements that names no certification.
 *
 * It is the tool's, so it is given only to a caller who may act on the person in one of the tool's steps
 * ({@see self::STEPS}), and only for what the tool grants: the certifications that entering requires, or those a
 * program grants, where the tool is opened for a program through which the caller reaches the person. A caller who
 * holds a step for every person, by a role or a key's own permissions, is shown whether each requirement is met, as
 * the tool's steps say done or not whatever record the caller may read behind them. A caller who reaches the person
 * only through a program, an instructor, reads of the person the records of the steps their program's certification
 * carries and nothing else of the member roll, so they are shown whether a requirement is met only where they may
 * act on its step for the person.
 */
final readonly class OnboardingReads
{
    /**
     * The permissions of the onboarding tool's steps about the person (MEM-22), any one of which, held for the
     * person, opens the tool's read. Granting is the tool's last step, and gives the read of the certifications
     * named instead.
     */
    public const array STEPS = [
        Permission::MembersIdentityCheckCreate,
        Permission::MembersPrivatePhotoEdit,
        Permission::MembersProgramFieldEdit,
        Permission::AccessAccessCardCreate,
    ];

    /**
     * @param  Authorizer  $permissions  Whether the caller may act on the person in a step.
     * @param  StudentAuthorization  $studentAuthorization  Whether a narrowed token's person has students, as the scope step asks it.
     * @param  PersonRepository  $people  Finds the caller's person.
     * @param  ProgramInstructorList  $instructors  The programs on whose list of instructors the caller is.
     * @param  ProgramStudents  $students  Whether the person is the caller's student through the program.
     * @param  Certifications  $certifications  What entering requires.
     * @param  ProgramCertifications  $programCertifications  What a program grants.
     * @param  CertificationReferences  $references  The program the read names.
     */
    public function __construct(
        private Authorizer $permissions,
        private StudentAuthorization $studentAuthorization,
        private PersonRepository $people,
        private ProgramInstructorList $instructors,
        private ProgramStudents $students,
        private Certifications $certifications,
        private ProgramCertifications $programCertifications,
        private CertificationReferences $references,
    ) {}

    /**
     * Whether the caller may open the tool for the person: true where they hold a step for every person, and are
     * shown whether each requirement is met; false where they hold one for this person only through a program.
     *
     * @param  Caller  $caller  Who reads.
     * @param  Person  $person  The person the path named.
     * @return bool|Refusal A refusal with code `permissionMissing`, naming the first step's permission, for a caller
     *                      who holds no step for the person; `secondFactorNeeded` where only that stands in the way;
     *                      `scopeExcludes` for a narrowed personal token whose choice does not include the members.
     */
    public function opener(Caller $caller, Person $person): bool|Refusal
    {
        $scope = $this->tokenRefusal($caller, Permission::MembersPersonListMineView);
        if ($scope !== null) {
            return $scope;
        }
        $secondFactor = null;
        $opens = false;
        foreach (self::STEPS as $permission) {
            // A narrowed token opens it only by a step whose area its choice gives.
            if ($this->tokenRefusal($caller, $permission) !== null) {
                continue;
            }
            $result = $this->permissions->checkRecord($caller, $permission, $person);
            if ($result === true) {
                $opens = true;
                break;
            }
            if ($result->code === RefusalCode::SecondFactorNeeded) {
                $secondFactor ??= $result;
            }
        }
        if (! $opens) {
            return $secondFactor ?? StandardRefusals::permissionMissing(self::STEPS[0]);
        }
        foreach (self::STEPS as $permission) {
            if ($this->tokenRefusal($caller, $permission) === null && $this->permissions->checkAllRecords($caller, $permission) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the tool grants, in the order the tool grants it: with no program, the certifications that entering
     * requires; with one, those it grants. A program is read only where it is in use and, for a caller who reaches
     * the person only through a program, where the caller is on its list of instructors and the person is their
     * student through it.
     *
     * @param  Caller  $caller  Who reads.
     * @param  Person  $person  The person.
     * @param  ?string  $programId  The program the tool is opened for, as sent; null for none.
     * @param  string  $field  The field that named the program.
     * @param  bool  $everyone  Whether the caller holds a step for every person.
     * @return list<Certification>|Refusal A refusal with code `unknownReference` naming the field for a program not
     *                                     in use, or one through which the caller does not reach the person.
     */
    public function granted(Caller $caller, Person $person, ?string $programId, string $field, bool $everyone): array|Refusal
    {
        if ($programId === null) {
            return $this->certifications->requiredToEnterInUse();
        }
        $program = $this->references->programOrNone($programId, $field);
        if ($program instanceof Refusal || $program === null) {
            return $program ?? [];
        }
        if (! $everyone && ! $this->teachesThrough($caller, $person, $program->id)) {
            return CertificationReferences::unknownProgram($field);
        }

        return $this->programCertifications->grantedOf([$program->id])[$program->id] ?? [];
    }

    /**
     * Whether the caller is shown whether a requirement is met. A caller who holds a step for every person is shown
     * each, but a narrowed personal token only those its choice gives the area of. A caller who reaches the
     * person only through a program is shown one only where they may act on its step for the person, within its
     * choice: the ID check by `members.identityCheck.create`; an agreement by `members.paperSignature.create`,
     * which both a signature request and a paper signature ask, and which no program limit reaches a person by, so
     * an instructor is shown an agreement's state only where a role gives it; a credential that accepts an access
     * card, alone or either, by `access.accessCard.create`, since whether it is met says whether the person holds
     * a card; and one that accepts the badge alone by `members.personList.view`, which Scan badge asks.
     *
     * @param  Caller  $caller  Who reads.
     * @param  Person  $person  The person.
     * @param  Requirement  $requirement  The requirement.
     * @param  bool  $everyone  Whether the caller holds a step for every person.
     */
    public function shows(Caller $caller, Person $person, Requirement $requirement, bool $everyone): bool
    {
        $permissions = match ($requirement->type) {
            RequirementType::IdentityCheck => [Permission::MembersIdentityCheckCreate],
            RequirementType::Agreement => [Permission::MembersPaperSignatureCreate],
            RequirementType::Credential => $requirement->accepts === CredentialAccepts::Badge ? [Permission::MembersPersonListView, Permission::MembersPersonListMineView] : [Permission::AccessAccessCardCreate],
        };
        if ($this->tokenRefusal($caller, $permissions[0]) !== null) {
            return false;
        }

        return $everyone || $this->permissions->checkRecord($caller, $permissions, $person) === true;
    }

    /**
     * Why a narrowed personal token does not reach what a permission gives to a read, as the scope step would
     * answer an operation that declared it, or null where it does: the read declares the list of people's permission,
     * so the scope step admits a token by that alone, and each way of the read asks its own here.
     *
     * @param  Caller  $caller  Who reads.
     * @param  Permission  $permission  What the way of the read asks.
     */
    public function tokenRefusal(Caller $caller, Permission $permission): ?Refusal
    {
        $refusal = TokenChoice::refusal($caller, $permission, false);
        if ($refusal !== null && TokenChoice::isGrantedToStudents($permission) && $this->studentAuthorization->getStudents($caller) !== null) {
            $refusal = TokenChoice::refusal($caller, $permission, false, true);
        }

        return $refusal;
    }

    /**
     * Whether the caller is on a program's list of instructors and the person is their student through it.
     *
     * @param  Caller  $caller  Who reads.
     * @param  Person  $person  The person.
     * @param  int  $programKey  The program's row key.
     */
    private function teachesThrough(Caller $caller, Person $person, int $programKey): bool
    {
        $holder = $caller->personId === null ? null : $this->people->find($caller->personId->value);

        return $holder !== null && in_array($programKey, $this->instructors->listPrograms($holder->id), true)
            && $this->students->listStudents($holder->id, [$person->id], $programKey) !== [];
    }
}
