<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\StudentAuthorization;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\People\ListPersonRequirementsRequest;
use App\Http\Resources\Reference;
use App\Http\Resources\Requirements\PersonRequirement;
use App\Http\Resources\Requirements\PersonRequirementList;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Services\Certifications\CertificationReferences;
use App\Services\Certifications\OnboardingReads;
use App\Services\Certifications\PersonRequirementsReader;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Refusal;
use App\Support\Requirements\PersonRequirementsRead;

/**
 * List what some certifications require of a person, and whether they meet each now (CERT-15,
 * ACC-30, MEM-22, API-5), a page at a time, the person and the certifications read beside every page: each requirement of each certification's joined list, the one the grant judges
 * ({@see CertificationRequirements::joined()}), with what it comes from, the certification or an area, and whether
 * the person meets it, worked out from their records at the read. Nothing of the records behind it is given. The
 * onboarding tool and the page that grants a certification call it when they open. It is read in two ways and no
 * other.
 *
 * Naming the certifications, one to ten, it is given to a caller who may grant each to the person, as granting asks
 * it: by a role, within its limit, or through a certification that carries the permission, within its program. Each
 * certification's list comes under it, in the order named, and a certification the caller may not grant is answered
 * as one not found.
 *
 * Naming none, it is the onboarding tool's ({@see OnboardingReads}): given to a caller who may act on the person in
 * one of the tool's steps, for what the tool grants alone, the certifications that entering requires or, with a
 * program the caller reaches the person through, those the program grants. Each requirement comes once, under the
 * certifications whose lists hold it, and whether it is met is left out for a caller who reaches the person only
 * through a program and may not act on its step.
 *
 * Either way a person the caller may not see is refused as one that does not exist is, and the answer names the
 * certifications read. No relationship gives the read (CERT-15): an instructor reaches their student, whom they may
 * see (PRM-15), and is then asked what their program carries, as anyone is.
 */
final readonly class ListPersonRequirements
{
    /**
     * @param  Authorizer  $permissions  Whether the caller may grant.
     * @param  CertificationReferences  $references  The certifications the query names, as the caller may grant them.
     * @param  OnboardingReads  $onboarding  Who reads what the onboarding tool grants, and whether the caller's token reaches the grant.
     * @param  PersonRequirementsReader  $reader  Each certification's list as it stands for the person, and the onboarding tool's read.
     * @param  RecordPermissions  $records  The refusal of a caller who reached the person and may do neither, made equal to an id of none's.
     * @param  StudentAuthorization  $students  Whether the caller reaches the person as their instructor.
     */
    public function __construct(
        private Authorizer $permissions,
        private CertificationReferences $references,
        private OnboardingReads $onboarding,
        private PersonRequirementsReader $reader,
        private RecordPermissions $records,
        private StudentAuthorization $students,
    ) {}

    /**
     * @param  ListPersonRequirementsRequest  $request  The certifications, or the program the onboarding tool is opened for.
     * @param  Person  $personId  The person the path named.
     * @return PersonRequirementList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give. Naming the certifications: `permissionMissing`
     *                                       naming the permission to grant for a caller who may grant nothing,
     *                                       and `unknownReference` naming `certificationId` for a certification
     *                                       not found, deleted, or one the caller may not grant. Naming none:
     *                                       `permissionMissing` for a caller who may act on the person in no step
     *                                       of the onboarding tool, and `unknownReference` naming `programId` for
     *                                       a program not in use or one through which the caller does not reach
     *                                       the person.
     */
    public function __invoke(ListPersonRequirementsRequest $request, Person $personId): PersonRequirementList|Refusal
    {
        $caller = Caller::of($request);
        $ids = $request->certificationIds();
        if ($ids !== null) {
            $read = $this->asAtRecords($request, $personId, $this->named($caller, $personId, $ids));

            return $read instanceof Refusal ? $read : $this->reader->page($read, $request->page());
        }
        $everyone = $this->onboarding->opener($caller, $personId);
        $read = $everyone instanceof Refusal ? $this->asAtRecords($request, $personId, $everyone) : $this->reader->onboarding($caller, $personId, $request->programId(), $everyone);

        return $read instanceof Refusal ? $read : $this->reader->page($read, $request->page());
    }

    /**
     * A refusal of a caller who reached the person and may do neither read, answered as an id of none is answered
     * them ({@see RecordPermissions::notPermittedAt()}), so the person and nobody are told apart by nothing; any
     * other answer as it is. An instructor who reached their student, whom they may see (PRM-15), is told the
     * permission the read asked of them ({@see RecordPermissions::notPermitted()}), which tells them nothing of the
     * person they do not see already.
     *
     * @param  ListPersonRequirementsRequest  $request  The call.
     * @param  Person  $person  The person the path named.
     * @param  PersonRequirementsRead|Refusal  $result  The whole read, or the tool's refusal to open.
     */
    private function asAtRecords(ListPersonRequirementsRequest $request, Person $person, PersonRequirementsRead|Refusal $result): PersonRequirementsRead|Refusal
    {
        if (! $result instanceof Refusal || $result->code !== RefusalCode::PermissionMissing || ! $result->permission instanceof Permission) {
            return $result;
        }
        if ($this->students->listStudentsAmong(Caller::of($request), [$person]) !== []) {
            return RecordPermissions::notPermitted($request, $result->permission);
        }

        return $this->records->notPermittedAt($request, 'personId', $result->permission);
    }

    /**
     * The read that names the certifications: each one's list under it, in the order named, for a caller who may
     * grant each to the person.
     *
     * @param  Caller  $caller  Who reads.
     * @param  Person  $person  The person the path named.
     * @param  list<string>  $ids  The certifications' ids, as sent.
     */
    private function named(Caller $caller, Person $person, array $ids): PersonRequirementsRead|Refusal
    {
        $grants = $this->permissions->checkOperation($caller, Permission::CertificationsCertificationHoldingCreate);
        if ($grants instanceof Refusal) {
            return $grants;
        }
        $scope = $this->onboarding->tokenRefusal($caller, Permission::CertificationsCertificationHoldingCreate);
        if ($scope !== null) {
            return $scope;
        }
        $certifications = $this->references->certificationsToRead($caller, Permission::CertificationsCertificationHoldingCreate, $ids, ListPersonRequirementsRequest::FIELD);
        if ($certifications instanceof Refusal) {
            return $certifications;
        }
        $read = $this->reader->read($certifications, $person);
        $summaries = [];
        $items = [];
        foreach ($certifications as $certification) {
            $summary = Reference::of($certification);
            $summaries[] = $summary;
            foreach ($read[$certification->id] ?? [] as [, $result, $met, $from]) {
                $items[] = PersonRequirement::of([$summary], $result, $met, $from);
            }
        }

        return new PersonRequirementsRead(Reference::of($person), $summaries, $items);
    }
}
