<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Enums\Catalogue\Permission;
use App\Enums\Requirements\RequirementHolderType;
use App\Http\Requests\Certifications\ListPersonRequirementsRequest;
use App\Http\Resources\Certifications\CertificationSummary;
use App\Http\Resources\Requirements\PersonRequirement;
use App\Http\Resources\Requirements\PersonRequirementList;
use App\Http\Resources\Requirements\RequirementFrom;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\People\Person;
use App\Models\Requirements\Requirement;
use App\Services\Certifications\CertificationAnswers;
use App\Services\Certifications\CertificationReferences;
use App\Services\Certifications\CertificationRequirements;
use App\Support\Api\Caller;
use App\Support\Refusal;
use App\Support\Requirements\JoinedRequirement;
use Psr\Clock\ClockInterface;

/**
 * Read what some certifications require of a person, and whether they meet each now (docs/design.md CERT-15,
 * ACC-30): each requirement of each certification's joined list, the one the grant judges
 * ({@see CertificationRequirements::joined()}), the certifications in the order sent and each list in its order,
 * with the certification it is of, what it comes from, the certification or an area, and whether the person meets
 * it, worked out from their records at the read. Nothing of
 * the records behind it is given. The onboarding tool draws its steps from it. It is given only to a caller who
 * may grant each certification to the person, as granting asks it: by a role, within its limit, or through a
 * certification that carries the permission, within its course. A person the caller may not see is answered as
 * one that does not exist, and a certification the caller may not grant as one not found. Each certification is
 * named once, ten at most.
 */
final readonly class ListPersonRequirements
{
    /**
     * @param  CertificationReferences  $references  The certifications the query names, as the caller may grant them.
     * @param  CertificationRequirements  $requirements  Each certification's list, and whether the person meets each.
     * @param  CertificationAnswers  $answers  Each requirement, as its certification's answer names it.
     * @param  ClockInterface  $clock  The moment the person's records are read at.
     */
    public function __construct(
        private CertificationReferences $references,
        private CertificationRequirements $requirements,
        private CertificationAnswers $answers,
        private ClockInterface $clock,
    ) {}

    /**
     * Read them.
     *
     * @param  ListPersonRequirementsRequest  $request  The certifications.
     * @param  Person  $personId  The person the path named.
     * @return PersonRequirementList|Refusal A refusal with code `unknownReference` naming `certificationId` for a
     *                                       certification not found, deleted, or one the caller may not grant.
     */
    public function __invoke(ListPersonRequirementsRequest $request, Person $personId): PersonRequirementList|Refusal
    {
        $certifications = $this->references->certificationsToRead(Caller::of($request), Permission::CertificationsHoldingGrant, $request->certificationIds(), ListPersonRequirementsRequest::FIELD);
        if ($certifications instanceof Refusal) {
            return $certifications;
        }
        // Each joined list is read once, as the grant reads it, and its answer and whether it is met are both
        // worked out from that one reading.
        $joined = $this->requirements->joined($certifications);
        $met = $this->requirements->metOf($joined, $personId, \DateTimeImmutable::createFromInterface($this->clock->now()));
        $answers = $this->answers->answersOfLists(array_map(static fn (array $list): array => array_map(static fn (JoinedRequirement $each): Requirement => $each->requirement, $list), $joined));
        $items = [];
        foreach ($certifications as $certification) {
            $summary = CertificationSummary::of($certification);
            $own = new RequirementFrom(RequirementHolderType::Certification, $certification->publicId(), $certification->name);
            foreach ($joined[$certification->id] ?? [] as $each) {
                $from = $each->area === null ? $own : new RequirementFrom(RequirementHolderType::Area, $each->area->publicId(), $each->area->name);
                $items[] = PersonRequirement::of($summary, $answers[$certification->id][$each->requirement->id], $met[$each->requirement->id] ?? false, $from);
            }
        }

        return new PersonRequirementList(PersonSummary::of($personId), $items);
    }
}
