<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\StudentReach;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Requirements\RequirementHolderType;
use App\Http\Requests\People\ListPersonRequirementsRequest;
use App\Http\Resources\Certifications\CertificationSummary;
use App\Http\Resources\Requirements\PersonRequirement;
use App\Http\Resources\Requirements\PersonRequirementList;
use App\Http\Resources\Requirements\Requirement;
use App\Http\Resources\Requirements\RequirementFrom;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Requirements\Requirement as RequirementRow;
use App\Services\Certifications\CertificationAnswers;
use App\Services\Certifications\CertificationReferences;
use App\Services\Certifications\CertificationRequirements;
use App\Services\Certifications\OnboardingReads;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Refusal;
use App\Support\Requirements\JoinedRequirement;
use Psr\Clock\ClockInterface;

/**
 * Read what some certifications require of a person, and whether they meet each now (docs/design.md CERT-15,
 * ACC-30, MEM-22): each requirement of each certification's joined list, the one the grant judges
 * ({@see CertificationRequirements::joined()}), with what it comes from, the certification or an area, and whether
 * the person meets it, worked out from their records at the read. Nothing of the records behind it is given. It is
 * read in two ways and no other.
 *
 * Naming the certifications, one to ten, it is given to a caller who may grant each to the person, as granting asks
 * it: by a role, within its limit, or through a certification that carries the permission, within its course. Each
 * certification's list comes under it, in the order named, and a certification the caller may not grant is answered
 * as one not found.
 *
 * Naming none, it is the onboarding tool's ({@see OnboardingReads}): given to a caller who may act on the person in
 * one of the tool's steps, for what the tool grants alone, the certifications that entering requires or, with a
 * course the caller reaches the person through, those the course grants. Each requirement comes once, under the
 * certifications whose lists hold it, and whether it is met is left out for a caller who reaches the person only
 * through a course and may not act on its step.
 *
 * Either way a person the caller may not see is refused as one that does not exist is, and the answer names the
 * certifications read. No relationship gives the read (CERT-15): an instructor reaches their student, whom they may
 * see (PRM-15), and is then asked what their course carries, as anyone is.
 */
final readonly class ListPersonRequirements
{
    /**
     * @param  PermissionAnswer  $permissions  Whether the caller may grant.
     * @param  CertificationReferences  $references  The certifications the query names, as the caller may grant them.
     * @param  OnboardingReads  $onboarding  Who reads what the onboarding tool grants, and what of it they are shown.
     * @param  CertificationRequirements  $requirements  Each certification's list, and whether the person meets each.
     * @param  CertificationAnswers  $answers  Each requirement, as its certification's answer names it.
     * @param  ClockInterface  $clock  The moment the person's records are read at.
     * @param  RecordPermissions  $records  The refusal of a caller who reached the person and may do neither, made equal to an id of none's.
     * @param  StudentReach  $students  Whether the caller reaches the person as their instructor.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private CertificationReferences $references,
        private OnboardingReads $onboarding,
        private CertificationRequirements $requirements,
        private CertificationAnswers $answers,
        private ClockInterface $clock,
        private RecordPermissions $records,
        private StudentReach $students,
    ) {}

    /**
     * @param  ListPersonRequirementsRequest  $request  The certifications, or the course the onboarding tool is opened for.
     * @param  Person  $personId  The person the path named.
     * @return PersonRequirementList|Refusal Naming the certifications: a refusal with code `permissionMissing`
     *                                       naming the permission to grant for a caller who may grant nothing,
     *                                       and `unknownReference` naming `certificationId` for a certification
     *                                       not found, deleted, or one the caller may not grant. Naming none:
     *                                       `permissionMissing` for a caller who may act on the person in no step
     *                                       of the onboarding tool, and `unknownReference` naming `courseId` for
     *                                       a course not in use or one through which the caller does not reach
     *                                       the person.
     */
    public function __invoke(ListPersonRequirementsRequest $request, Person $personId): PersonRequirementList|Refusal
    {
        $caller = Caller::of($request);
        $ids = $request->certificationIds();
        if ($ids !== null) {
            return $this->asAtRecords($request, $personId, $this->named($caller, $personId, $ids));
        }
        $everyone = $this->onboarding->opener($caller, $personId);
        if ($everyone instanceof Refusal) {
            return $this->asAtRecords($request, $personId, $everyone);
        }
        $certifications = $this->onboarding->granted($caller, $personId, $request->courseId(), ListPersonRequirementsRequest::COURSE, $everyone);
        if ($certifications instanceof Refusal) {
            return $certifications;
        }
        $summaries = array_map(CertificationSummary::of(...), $certifications);
        $read = $this->read($certifications, $personId);
        // Each requirement once, under every certification whose list holds it: an agreement by its document, the
        // ID check once, and a credential by what it accepts.
        $once = [];
        foreach ($certifications as $index => $certification) {
            foreach ($read[$certification->id] ?? [] as [$requirement, $answer, $met, $from]) {
                $identity = $requirement->type->value.':'.($requirement->document_id ?? '').':'.($requirement->accepts->value ?? '');
                $once[$identity] ??= ['requirement' => $requirement, 'answer' => $answer, 'met' => $met, 'from' => $from, 'certifications' => []];
                $once[$identity]['certifications'][] = $summaries[$index];
            }
        }
        $items = [];
        foreach ($once as $each) {
            $shown = $this->onboarding->shows($caller, $personId, $each['requirement'], $everyone);
            $items[] = PersonRequirement::of($each['certifications'], $each['answer'], $shown ? $each['met'] : null, $each['from']);
        }

        return new PersonRequirementList(PersonSummary::of($personId), $summaries, $items);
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
     * @param  PersonRequirementList|Refusal  $answer  The read's answer, or the tool's refusal to open.
     */
    private function asAtRecords(ListPersonRequirementsRequest $request, Person $person, PersonRequirementList|Refusal $answer): PersonRequirementList|Refusal
    {
        if (! $answer instanceof Refusal || $answer->code !== RefusalCode::PermissionMissing || ! $answer->permission instanceof Permission) {
            return $answer;
        }
        if ($this->students->studentsAmong(Caller::of($request), [$person]) !== []) {
            return RecordPermissions::notPermitted($request, $answer->permission);
        }

        return $this->records->notPermittedAt($request, 'personId', $answer->permission);
    }

    /**
     * The read that names the certifications: each one's list under it, in the order named, for a caller who may
     * grant each to the person.
     *
     * @param  Caller  $caller  Who reads.
     * @param  Person  $person  The person the path named.
     * @param  list<string>  $ids  The certifications' ids, as sent.
     */
    private function named(Caller $caller, Person $person, array $ids): PersonRequirementList|Refusal
    {
        $grants = $this->permissions->forOperation($caller, Permission::CertificationsCertificationHoldingCreate);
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
        $read = $this->read($certifications, $person);
        $summaries = [];
        $items = [];
        foreach ($certifications as $certification) {
            $summary = CertificationSummary::of($certification);
            $summaries[] = $summary;
            foreach ($read[$certification->id] ?? [] as [, $answer, $met, $from]) {
                $items[] = PersonRequirement::of([$summary], $answer, $met, $from);
            }
        }

        return new PersonRequirementList(PersonSummary::of($person), $summaries, $items);
    }

    /**
     * Each certification's joined list as it stands for the person: each requirement, its answer, whether it is
     * met and what it comes from. Each list is read once, as the grant reads it, and its answer and whether it is
     * met are both worked out from that one reading.
     *
     * @param  list<Certification>  $certifications  The certifications.
     * @param  Person  $person  The person.
     * @return array<int, list<array{0: RequirementRow, 1: Requirement, 2: bool, 3: RequirementFrom}>> By the certification's row key, in its list's order.
     */
    private function read(array $certifications, Person $person): array
    {
        $joined = $this->requirements->joined($certifications);
        $met = $this->requirements->metOf($joined, $person, \DateTimeImmutable::createFromInterface($this->clock->now()));
        $answers = $this->answers->answersOfLists(array_map(static fn (array $list): array => array_map(static fn (JoinedRequirement $each): RequirementRow => $each->requirement, $list), $joined));
        $read = [];
        foreach ($certifications as $certification) {
            $own = new RequirementFrom(RequirementHolderType::Certification, $certification->publicId(), $certification->name);
            foreach ($joined[$certification->id] ?? [] as $each) {
                $from = $each->area === null ? $own : new RequirementFrom(RequirementHolderType::Area, $each->area->publicId(), $each->area->name);
                $read[$certification->id][] = [$each->requirement, $answers[$certification->id][$each->requirement->id], $met[$each->requirement->id] ?? false, $from];
            }
        }

        return $read;
    }
}
