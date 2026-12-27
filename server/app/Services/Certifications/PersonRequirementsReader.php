<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Enums\Requirements\RequirementHolderType;
use App\Http\Requests\People\ListPersonRequirementsRequest;
use App\Http\Resources\Reference;
use App\Http\Resources\Requirements\PersonRequirement;
use App\Http\Resources\Requirements\PersonRequirementList;
use App\Http\Resources\Requirements\Requirement;
use App\Http\Resources\Requirements\RequirementFrom;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Requirements\Requirement as RequirementRow;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use App\Support\Requirements\JoinedRequirement;
use App\Support\Requirements\PersonRequirementsRead;
use Psr\Clock\ClockInterface;

/**
 * What certifications require of a person, and whether they meet each now (CERT-15, ACC-30, MEM-22): each
 * certification's joined list, the one the grant judges, read once, and the onboarding tool's read, which names
 * no certification.
 *
 * The list of a person's requirements and the include of a person's read are both built and paged here, so the
 * two never disagree.
 */
final readonly class PersonRequirementsReader
{
    /**
     * @param  OnboardingReads  $onboarding  What the onboarding tool grants, and what of it the caller is shown.
     * @param  CertificationRequirements  $requirements  Each certification's list, and whether the person meets each.
     * @param  CertificationResources  $resources  Each requirement, as its certification's answer names it.
     * @param  ClockInterface  $clock  The moment the person's records are read at.
     * @param  CursorPager  $pager  Pages what is read.
     */
    public function __construct(
        private OnboardingReads $onboarding,
        private CertificationRequirements $requirements,
        private CertificationResources $resources,
        private ClockInterface $clock,
        private CursorPager $pager,
    ) {}

    /**
     * One page of what was read, its requirements in their order: the whole is worked out first and the page cut
     * from it (API-5), and the person and the certifications read come beside every page.
     *
     * @param  PersonRequirementsRead  $read  The whole read.
     * @param  PageRequest  $page  The page asked for.
     * @return PersonRequirementList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PersonRequirementsRead $read, PageRequest $page): PersonRequirementList|Refusal
    {
        $sliced = $this->pager->slice($read->requirements, $page, static fn (PersonRequirement $requirement): string => $requirement->certification->id->value.':'.$requirement->type->value.':'.($requirement->document->id->value ?? '').':'.($requirement->accepts->value ?? ''), boundTo: 'personRequirements:'.$read->person->id->value.':'.implode(',', array_map(static fn (Reference $certification): string => $certification->id->value, $read->certifications)));
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return new PersonRequirementList($read->person, $read->certifications, $sliced->items, $sliced->nextCursor, $sliced->previousCursor, $sliced->totalSize, $sliced->totalSizeIsMore);
    }

    /**
     * The onboarding tool's read, for a caller the tool opens for: the certifications that entering requires or,
     * with a program, those it grants; each requirement once, under the certifications whose lists hold it, and
     * whether it is met left out where the caller is not shown it.
     *
     * @param  Caller  $caller  Who reads, whom the tool opens for.
     * @param  Person  $person  The person.
     * @param  ?string  $programId  The program the tool is opened for; null for entering.
     * @param  bool  $everyone  Whether the caller holds a step for every person ({@see OnboardingReads::opener()}).
     * @return PersonRequirementsRead|Refusal A refusal with code `unknownReference` naming `programId` for a program
     *                                        not in use or one through which the caller does not reach the person.
     */
    public function onboarding(Caller $caller, Person $person, ?string $programId, bool $everyone): PersonRequirementsRead|Refusal
    {
        $certifications = $this->onboarding->granted($caller, $person, $programId, ListPersonRequirementsRequest::PROGRAM, $everyone);
        if ($certifications instanceof Refusal) {
            return $certifications;
        }
        $summaries = array_map(Reference::of(...), $certifications);
        $read = $this->read($certifications, $person);
        // Each requirement once, under every certification whose list holds it: an agreement by its document, the
        // ID check once, and a credential by what it accepts.
        $once = [];
        foreach ($certifications as $index => $certification) {
            foreach ($read[$certification->id] ?? [] as [$requirement, $result, $met, $from]) {
                $identity = $requirement->type->value.':'.($requirement->document_id ?? '').':'.($requirement->accepts->value ?? '');
                $once[$identity] ??= ['requirement' => $requirement, 'answer' => $result, 'met' => $met, 'from' => $from, 'certifications' => []];
                $once[$identity]['certifications'][] = $summaries[$index];
            }
        }
        $items = [];
        foreach ($once as $each) {
            $shown = $this->onboarding->shows($caller, $person, $each['requirement'], $everyone);
            $items[] = PersonRequirement::of($each['certifications'], $each['answer'], $shown ? $each['met'] : null, $each['from']);
        }

        return new PersonRequirementsRead(Reference::of($person), $summaries, $items);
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
    public function read(array $certifications, Person $person): array
    {
        $joined = $this->requirements->joined($certifications);
        $met = $this->requirements->metOf($joined, $person, \DateTimeImmutable::createFromInterface($this->clock->now()));
        $resources = $this->resources->getResourcesByList(array_map(static fn (array $list): array => array_map(static fn (JoinedRequirement $each): RequirementRow => $each->requirement, $list), $joined));
        $read = [];
        foreach ($certifications as $certification) {
            $own = new RequirementFrom(RequirementHolderType::Certification, $certification->publicId(), $certification->name);
            foreach ($joined[$certification->id] ?? [] as $each) {
                $from = $each->area === null ? $own : new RequirementFrom(RequirementHolderType::Area, $each->area->publicId(), $each->area->name);
                $read[$certification->id][] = [$each->requirement, $resources[$certification->id][$each->requirement->id], $met[$each->requirement->id] ?? false, $from];
            }
        }

        return $read;
    }
}
