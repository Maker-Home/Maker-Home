<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Enums\Agreements\AgreementRequiredFor;
use App\Enums\Requirements\RequirementHolderType;
use App\Enums\Requirements\RequirementType;
use App\Models\Areas\Area;
use App\Models\Areas\AreaCertification;
use App\Models\Certifications\Certification;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Models\Requirements\Requirement;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Areas\AreaRequirements;
use App\Services\Documents\DocumentVersions;
use App\Services\Requirements\Requirements;
use App\Services\Requirements\RequirementsMet;
use App\Support\Areas\AreaChain;
use App\Support\Requirements\JoinedRequirement;
use App\Support\Requirements\RequirementToSet;

/**
 * What a person must have before a certification is granted to them (docs/design.md CERT-15): the one place a
 * certification's list of requirements is written, and judged for a person by {@see RequirementsMet}. The list is
 * sent whole and replaces the certification's own; a certification starts with none, and a deleted one keeps its
 * list. Each row goes through the audit path, as a change of the certification it belongs to. An agreement a
 * certification not deleted requires is not retired and keeps its signing ({@see Requirements::firstRequiring()}).
 */
final readonly class CertificationRequirements
{
    /**
     * @param  RequirementsMet  $met  Whether a person meets each requirement.
     * @param  Requirements  $lists  Writes the list, and reads the agreements a list names.
     * @param  AreaRequirements  $areas  What an area and each area above it list.
     * @param  DocumentVersions  $versions  The version each agreement stands at, for a refusal's words.
     * @param  AgreementDocuments  $agreements  The agreements required for entering the building and using tools.
     */
    public function __construct(
        private RequirementsMet $met,
        private Requirements $lists,
        private AreaRequirements $areas,
        private DocumentVersions $versions,
        private AgreementDocuments $agreements,
    ) {}

    /**
     * Write a certification's list whole, in the order given, inside the caller's transaction and under the
     * certification's row lock, which the caller holds, as {@see Requirements::write()} writes every holder's.
     *
     * @param  Certification  $certification  The certification, saved and locked.
     * @param  list<RequirementToSet>  $requirements  The list, as {@see Requirements::checked()} answered it.
     */
    public function set(Certification $certification, array $requirements): void
    {
        $this->lists->write(RequirementHolderType::Certification, $certification->id, $requirements);
    }

    /**
     * Each certification's requirements, in its order, in one statement however many.
     *
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @return array<int, list<Requirement>> By the certification's row key; a certification that has none is left out.
     */
    public function of(array $certificationKeys): array
    {
        if ($certificationKeys === []) {
            return [];
        }
        $lists = [];
        foreach (Requirement::query()->whereIn('certification_id', array_values(array_unique($certificationKeys)))->orderBy('certification_id')->orderBy('position')->get() as $requirement) {
            $lists[(int) $requirement->certification_id][] = $requirement;
        }

        return $lists;
    }

    /**
     * The joined list each certification is granted on (CERT-15, ACC-30, AGR-4): first, for each area that marks it
     * as required, by their row keys, the agreements required for entering the building and using tools, in the
     * order they were made, each named as that area's, as a door there asks them, and then what that area and every
     * area above it list, each chain as {@see AreaRequirements::ofChains()} answers it, nearest first; then the
     * certification's own list in its order. An agreement required for entering is no row of any list: it stands
     * in the joined list as a row of its own that is never written, keyed by its document's row key negated, so
     * it never meets a written row's key ({@see everywhere()}). Each requirement is in it once, an agreement by its document and the ID check once, where it
     * is first found, so an agreement an area and the certification both list is the area's. An area retired
     * marks nothing, and one that attaches the certification without the mark gives nothing. This is the one
     * answer of what a grant asks: the grant and the read of a person's requirements both take it. A fixed
     * number of statements however many certifications: their own lists, the marks, the marking areas, the
     * areas above them, the agreements required for entering, and the areas' lists.
     *
     * @param  list<Certification>  $certifications  The certifications.
     * @return array<int, list<JoinedRequirement>> By the certification's row key; one that requires nothing is left out.
     */
    public function joined(array $certifications): array
    {
        $keys = array_values(array_unique(array_map(static fn (Certification $certification): int => $certification->id, $certifications)));
        if ($keys === []) {
            return [];
        }
        $own = $this->of($keys);
        $markedBy = [];
        $areaKeys = [];
        $marks = AreaCertification::query()->where('required', true)->whereIn('certification_id', $keys)
            ->whereIn('area_id', Area::query()->select('areas.id')->whereNull('areas.retired_at'))
            ->orderBy('area_id')->get(['area_id', 'certification_id']);
        foreach ($marks as $mark) {
            $markedBy[$mark->certification_id][] = $mark->area_id;
            $areaKeys[$mark->area_id] = $mark->area_id;
        }
        $areas = [];
        foreach ($areaKeys === [] ? [] : Area::query()->whereKey(array_values($areaKeys))->orderBy('id')->get() as $area) {
            $areas[$area->id] = $area;
        }
        $above = Area::above(array_values($areas));
        $chains = [];
        $chainOf = [];
        foreach ($areas as $areaKey => $area) {
            $chainOf[$areaKey] = count($chains);
            $chains[] = AreaChain::of($area, $above);
        }
        $listed = $chains === [] ? [] : $this->areas->ofChains($chains);
        $everywhere = $chains === [] ? [] : self::everywhere($this->agreements->requiredFor(AgreementRequiredFor::Access));
        $joined = [];
        foreach ($keys as $certificationKey) {
            $seen = [];
            $list = [];
            foreach ($markedBy[$certificationKey] ?? [] as $areaKey) {
                foreach ($everywhere as $row) {
                    $identity = Requirements::identity($row->type->value, $row->document_id);
                    if (! isset($seen[$identity])) {
                        $seen[$identity] = true;
                        $list[] = new JoinedRequirement($row, $areas[$areaKey]);
                    }
                }
                foreach ($listed[$chainOf[$areaKey]] ?? [] as $areaRequirement) {
                    $identity = Requirements::identity($areaRequirement->requirement->type->value, $areaRequirement->requirement->document_id);
                    if (! isset($seen[$identity])) {
                        $seen[$identity] = true;
                        $list[] = new JoinedRequirement($areaRequirement->requirement, $areas[$areaRequirement->areaKey] ?? $above[$areaRequirement->areaKey] ?? null);
                    }
                }
            }
            foreach ($own[$certificationKey] ?? [] as $requirement) {
                $identity = Requirements::identity($requirement->type->value, $requirement->document_id);
                if (! isset($seen[$identity])) {
                    $seen[$identity] = true;
                    $list[] = new JoinedRequirement($requirement, null);
                }
            }
            if ($list !== []) {
                $joined[$certificationKey] = $list;
            }
        }

        return $joined;
    }

    /**
     * Whether one person meets each requirement of some joined lists already read, at a moment, as
     * {@see RequirementsMet} answers it: a fixed number of statements however many lists.
     *
     * @param  array<int, list<JoinedRequirement>>  $lists  Each joined list, by its certification's row key.
     * @param  Person  $person  The person, a whole record.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, bool> By the requirement's row key.
     */
    public function metOf(array $lists, Person $person, \DateTimeImmutable $at): array
    {
        $requirements = self::rowsOf($lists);

        return $requirements === [] ? [] : $this->met->ofEach($requirements, [$person], $at)[$person->id] ?? [];
    }

    /**
     * Of some people and some certifications, each requirement of each certification's joined list
     * ({@see joined()}) each person does not meet at a moment, as {@see RequirementsMet} answers it: a fixed
     * number of statements however many people and certifications. Each person is judged as their whole record
     * stands, their date of birth included: one loaded with only a few columns is read again whole, never judged
     * an adult for want of it.
     *
     * @param  list<Person>  $people  The people, whole records where they can be.
     * @param  list<Certification>  $certifications  The certifications.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, array<int, list<JoinedRequirement>>> By the person's row key, then the certification's,
     *                                                         in the joined list's order; a person who meets
     *                                                         every one, and a certification they meet, is left out.
     */
    public function unmet(array $people, array $certifications, \DateTimeImmutable $at): array
    {
        $lists = $people === [] ? [] : $this->joined($certifications);
        if ($lists === []) {
            return [];
        }
        $met = $this->met->ofEach(self::rowsOf($lists), $people, $at);
        $unmet = [];
        foreach ($people as $person) {
            foreach ($lists as $certificationKey => $requirements) {
                foreach ($requirements as $joined) {
                    if (! ($met[$person->id][$joined->requirement->id] ?? false)) {
                        $unmet[$person->id][$certificationKey][] = $joined;
                    }
                }
            }
        }

        return $unmet;
    }

    /**
     * Some certifications with what a person lacks of each, as the refusal `requirementsNotMet` names them
     * (CERT-15): each requirement by its type, the agreement at the version it stands at, and which credential
     * meets it, and nothing of the person's records. Two statements however many: the agreements and their
     * versions.
     *
     * @param  array<int, list<JoinedRequirement>>  $unmet  What is not met, by the certification's row key.
     * @param  list<Certification>  $certifications  The certifications, in the order they are named.
     * @return list<array{id: string, name: string, unmetRequirements: list<array{type: string, document: ?array{id: string, title: string, mustBeSigned: bool}, accepts: ?string}>}> Those with anything unmet, in the order given.
     */
    public function described(array $unmet, array $certifications): array
    {
        $agreements = $this->lists->agreementsOf(self::rowsOf($unmet));
        $current = $this->versions->currentOf(array_values($agreements));
        $described = [];
        foreach ($certifications as $certification) {
            if (! isset($unmet[$certification->id])) {
                continue;
            }
            $items = [];
            foreach ($unmet[$certification->id] as $joined) {
                $agreement = $joined->requirement->document_id === null ? null : $agreements[$joined->requirement->document_id];
                $items[] = [
                    'type' => $joined->requirement->type->value,
                    'document' => $agreement === null ? null : ['id' => $agreement->public_id, 'title' => $current[$agreement->id]->title, 'mustBeSigned' => $agreement->mustBeSigned()],
                    'accepts' => $joined->requirement->accepts?->value,
                ];
            }
            $described[] = ['id' => $certification->public_id, 'name' => $certification->name, 'unmetRequirements' => $items];
        }

        return $described;
    }

    /**
     * The agreements required for entering the building and using tools as rows of a joined list (AGR-4): each an
     * agreement requirement that names its document, never written, keyed by the document's row key negated.
     *
     * @param  list<Document>  $agreements  The agreements, in order.
     * @return list<Requirement>
     */
    private static function everywhere(array $agreements): array
    {
        $rows = [];
        foreach ($agreements as $agreement) {
            $row = new Requirement(['type' => RequirementType::Agreement, 'document_id' => $agreement->id]);
            $row->id = -$agreement->id;
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * The rows of some joined lists, each once.
     *
     * @param  array<int, list<JoinedRequirement>>  $lists  The lists.
     * @return list<Requirement>
     */
    private static function rowsOf(array $lists): array
    {
        $rows = [];
        foreach ($lists as $list) {
            foreach ($list as $joined) {
                $rows[$joined->requirement->id] = $joined->requirement;
            }
        }

        return array_values($rows);
    }
}
