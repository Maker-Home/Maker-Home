<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\Access\AccessCertifications;
use App\Enums\Certifications\CertificationState;
use App\Models\Areas\Area;
use App\Models\Areas\AreaCertification;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Models\Tools\ToolCertification;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Memberships\MembershipDays;
use App\Support\Access\AreaCertifications;
use App\Support\Access\PlaceCertifications;
use App\Support\Areas\AreaChain;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * What the access decision reads of certifications (docs/design.md CERT-2, CERT-6, ACC-2 step 7, P6), in
 * a fixed number of statements however deep the place sits and however much is inside it: what the tool
 * lists, what each area on the way marks as required, and what is attached to each of those areas or to
 * any tool or area inside it that is not retired; and where a person's holdings stand on the day of the
 * moment, as the certifications part works it out. It decides nothing, and writes nothing.
 */
final readonly class AccessCertificationReader implements AccessCertifications
{
    /**
     * @param  ConnectionResolverInterface  $connections  Reads what is attached inside each area. Its default connection is asked at each call.
     * @param  CertificationHoldings  $holdings  The last grant of each holding, and where it stands.
     * @param  MembershipDays  $days  The organization's day of a moment.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CertificationHoldings $holdings,
        private MembershipDays $days,
    ) {}

    /**
     * What a place asks for.
     *
     * @param  Tool|Area  $place  The tool or the area.
     */
    #[\Override]
    public function listRequiredAt(Tool|Area $place): PlaceCertifications
    {
        return $this->listRequiredByPlace([$place])[0];
    }

    /**
     * What each of some places asks for, in the same statements however many there are: the areas the
     * tools are in, every area above them, what the tools list, what the areas mark as required, what is
     * attached inside each area, and the certifications named, each read once for them all.
     *
     * @param  list<Tool|Area>  $places  The tools and the areas.
     * @return list<PlaceCertifications> One for each place, in the order given.
     */
    #[\Override]
    public function listRequiredByPlace(array $places): array
    {
        if ($places === []) {
            return [];
        }
        $toolAreaKeys = [];
        $toolAreas = [];
        $toolKeys = [];
        foreach ($places as $place) {
            if ($place instanceof Tool) {
                $toolKeys[] = $place->id;
                // A tool whose area was read already is not read again.
                $loaded = $place->relationLoaded('area') ? $place->getRelation('area') : null;
                if ($loaded instanceof Area) {
                    $toolAreas[$loaded->id] = $loaded;
                } elseif ($place->area_id !== null) {
                    $toolAreaKeys[] = $place->area_id;
                }
            }
        }
        $toolAreaKeys = array_values(array_diff(array_unique($toolAreaKeys), array_keys($toolAreas)));
        if ($toolAreaKeys !== []) {
            foreach (Area::query()->whereIn('id', $toolAreaKeys)->get() as $area) {
                $toolAreas[$area->id] = $area;
            }
        }
        /** @var list<?Area> $starts */
        $starts = array_map(static fn (Tool|Area $place): ?Area => $place instanceof Tool ? ($place->area_id === null ? null : ($toolAreas[$place->area_id] ?? null)) : $place, $places);
        $present = array_values(array_filter($starts, static fn (?Area $start): bool => $start !== null));
        $above = Area::above($present);
        /** @var list<list<Area>> $chains */
        $chains = array_map(static fn (?Area $start): array => $start === null ? [] : array_reverse(AreaChain::of($start, $above)->areas), $starts);
        $areaKeys = [];
        foreach ($chains as $areas) {
            foreach ($areas as $area) {
                $areaKeys[$area->id] = $area->id;
            }
        }
        $areaKeys = array_values($areaKeys);
        $listed = [];
        if ($toolKeys !== []) {
            foreach (ToolCertification::query()->whereIn('tool_id', $toolKeys)->orderBy('id')->get(['tool_id', 'certification_id']) as $row) {
                $listed[$row->tool_id][] = $row->certification_id;
            }
        }
        $required = [];
        $inside = [];
        if ($areaKeys !== []) {
            foreach (AreaCertification::query()->whereIn('area_id', $areaKeys)->where('required', true)->get() as $row) {
                $required[$row->area_id][] = $row->certification_id;
            }
            $marks = implode(', ', array_fill(0, count($areaKeys), '?'));
            $rows = $this->connections->connection()->select(
                "WITH RECURSIVE down(root, id) AS (SELECT id, id FROM areas WHERE id IN ({$marks}) UNION SELECT down.root, a.id FROM areas a JOIN down ON a.parent_id = down.id WHERE a.retired_at IS NULL) "
                .'SELECT down.root AS root, ac.certification_id AS certification FROM down JOIN area_certifications ac ON ac.area_id = down.id '
                .'UNION SELECT down.root, tc.certification_id FROM down JOIN tools t ON t.area_id = down.id AND t.retired_at IS NULL JOIN tool_certifications tc ON tc.tool_id = t.id',
                $areaKeys,
            );
            foreach ($rows as $row) {
                /** @var object{root: int|string, certification: int|string} $row */
                $inside[(int) $row->root][] = (int) $row->certification;
            }
        }
        $wanted = [];
        foreach ($listed as $keys) {
            array_push($wanted, ...$keys);
        }
        foreach ($areaKeys as $key) {
            array_push($wanted, ...($required[$key] ?? []), ...(isset($required[$key]) ? [] : ($inside[$key] ?? [])));
        }
        $certifications = [];
        if ($wanted !== []) {
            foreach (Certification::query()->with(['program', 'refresherProgram'])->whereIn('id', array_values(array_unique($wanted)))->orderBy('name')->orderBy('id')->get() as $certification) {
                $certifications[$certification->id] = $certification;
            }
        }
        $pick = static fn (array $keys): array => array_values(array_filter($certifications, static fn (Certification $certification): bool => in_array($certification->id, $keys, true)));
        $answer = [];
        foreach ($places as $at => $place) {
            $levels = [];
            foreach ($chains[$at] as $area) {
                $own = $required[$area->id] ?? [];
                $levels[] = new AreaCertifications($area, $pick($own), array_values(array_unique($inside[$area->id] ?? [])), $own === [] ? array_slice($pick($inside[$area->id] ?? []), 0, PlaceCertifications::MOST_CHOICES) : []);
            }
            $answer[] = new PlaceCertifications($pick($place instanceof Tool ? ($listed[$place->id] ?? []) : []), $levels);
        }

        return $answer;
    }

    /**
     * Where a person's holdings of some certifications stand on the organization's day of a moment.
     *
     * @param  Person  $person  The person.
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, CertificationState> By the certification's row key.
     */
    #[\Override]
    public function getStatuses(Person $person, array $certificationKeys, \DateTimeImmutable $at): array
    {
        return $this->getStatusesByPerson([$person], $certificationKeys, $at)[$person->id] ?? [];
    }

    /**
     * Where each of some people's holdings of some certifications stand on the organization's day of a
     * moment, in three statements for them all.
     *
     * @param  list<Person>  $people  The people.
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, array<int, CertificationState>> By the person's row key, then the certification's.
     */
    #[\Override]
    public function getStatusesByPerson(array $people, array $certificationKeys, \DateTimeImmutable $at): array
    {
        if ($people === [] || $certificationKeys === []) {
            return [];
        }
        $holdings = CertificationHolding::query()->with('certification')->whereIn('person_id', array_map(static fn (Person $person): int => $person->id, $people))->whereIn('certification_id', $certificationKeys)->whereNull('revoked_at')->get()->all();
        $last = $this->holdings->lastGrants(array_values($holdings));
        $day = $this->days->dayOf($at);
        $standings = [];
        foreach ($holdings as $holding) {
            $grant = $last[$holding->id] ?? null;
            if ($grant !== null) {
                $standings[$holding->person_id][$holding->certification_id] = $this->holdings->getStatus($holding, $holding->certification, $grant, $day)->state;
            }
        }

        return $standings;
    }
}
