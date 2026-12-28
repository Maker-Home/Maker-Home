<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\SettingsReader;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\PluginReferenceType;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Services\Areas\Areas;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationDetails;
use App\Support\Imports\ImportedPerson;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\ImportTally;
use App\Support\Imports\LineDetails;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

/**
 * Grants the certifications that the groups a source's people are in stand for, through the certifications
 * part, once every person of the run is placed, and makes a certification for each group that nothing here
 * stands for yet (CERT-12, CERT-13, MIG-21, MIG-22).
 *
 * What a group stands for is first the certification map an admin draws, kept by the source's name and the
 * group's id ({@see ImportSettings::CERTIFICATION_MAP}), an empty list marking a group that stands for no
 * certification and a certification since deleted standing for nothing; else the live link an earlier run
 * made, a made certification an admin deleted standing for nothing and never made again; else, for each
 * group the source gave in the run, a certification is made in a transaction of its own, named and described
 * as the group, never expiring, granted by no program, carrying no permissions and requiring nothing, in the
 * area in use whose name the group's name holds or in none, linked to the group, counted as made and listed,
 * and granted to the group's people in the same run, a dry run making it inside the run's own transaction,
 * which is rolled back. A person placed here who never held the certification is granted it, by the method
 * `import`, from the first day the source gives for them in the group, else the run's day, and once where two
 * groups stand for one, from the earlier day; a person who holds or once held it is left, so a second run
 * changes nothing, but for one whose every holding of it the import revoked, who is granted it again, and
 * one whose holding a person or a key revoked is listed, since nothing revoked here by hand is given back;
 * where the holding then stands is worked out as any holding's is; a day that is not a day grants nothing
 * from that group and is listed by the person; a certification that carries permissions is never granted by
 * an import (PRM-7), the person listed for an admin to grant it by hand. Nothing is announced, and the import
 * changes nothing of a certification once it is made. A whole run revokes, as the system, each holding of a
 * certification the map names whose last grant is the import's, of a person placed who is in no group that
 * stands for it now, the person listed once; a holding granted by hand or by a session is never touched, and
 * a person whose record is not placed is listed already and nothing more is listed for them. For a whole run
 * each group is a line of the comparison, and a linked certification whose group is gone from the source is
 * listed once, revoked for everyone the import granted it to and kept.
 */
final readonly class ImportedCertifications
{
    /** The longest name a certification takes. */
    private const int NAME_MAX = 100;

    /** The longest description a certification takes. */
    private const int DESCRIPTION_MAX = 2000;

    /** What sets a group's name apart into the area and the rest. */
    private const string NAME_DASH = ' - ';

    /**
     * Why the import revoked a holding it granted, which a later grant from a group reads as its own. It is
     * compared against the revocations already stored, so a change of its words makes every earlier one read
     * as a revoke by hand.
     */
    public const string LEFT_GROUP_REASON = 'Left the group at the old member system.';

    /** What the run lists of a person placed whose holding it revoked because they left a group. */
    public const string REVOKED = 'They left a group at the source, so the certification it stands for was revoked.';

    /** What the run lists of a person a group gives a certification that a person or a key revoked here. */
    public const string REVOKED_BY_HAND = 'The source puts them in a group that stands for a certification revoked here by hand, so the import grants it again to nobody.';

    /**
     * @param  SettingsReader  $settings  The certification map.
     * @param  ImportLinks  $links  The person a record is linked to, and the certification a group is.
     * @param  Certifications  $certifications  The certifications the map names, and makes them.
     * @param  CertificationHoldings  $holdings  Grants what the groups bring, and the run's day.
     * @param  Areas  $areas  The areas in use a made certification belongs to.
     * @param  ConnectionResolverInterface  $connections  Each certification's transaction. Its default connection is asked at each call.
     */
    public function __construct(
        private SettingsReader $settings,
        private ImportLinks $links,
        private Certifications $certifications,
        private CertificationHoldings $holdings,
        private Areas $areas,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * The certifications here each of a source's groups stands for, by the source's id for the group: for a
     * group the map has an entry for, those it names that exist and are not deleted, none where it names
     * none; else, for a group linked to a certification an earlier run made, that one, or none for one
     * deleted since. A group that is neither is not named.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name, which the map is kept under.
     * @return array<string, list<Certification>>
     */
    public function certificationMap(int $pluginId, string $sourceName): array
    {
        $map = $this->settings->structured(ImportSettings::CERTIFICATION_MAP)[$sourceName] ?? [];
        $found = [];
        foreach (is_array($map) ? $map : [] as $group => $certificationIds) {
            if (! is_array($certificationIds)) {
                continue;
            }
            $found[(string) $group] = [];
            foreach ($certificationIds as $certificationId) {
                $certification = is_string($certificationId) ? $this->certifications->record($certificationId) : null;
                if ($certification !== null && $certification->retired_at === null) {
                    $found[(string) $group][$certification->id] = $certification;
                }
            }
        }
        foreach ($this->links->linkedOfType($pluginId, ImportLinkType::Certification) as $group => $certificationId) {
            if (array_key_exists($group, $found)) {
                continue;
            }
            $certification = Certification::query()->whereKey($certificationId)->first();
            $found[$group] = $certification !== null && $certification->retired_at === null ? [$certification->id => $certification] : [];
        }

        return array_map(array_values(...), $found);
    }

    /**
     * The area a group's name holds, by the areas' names: the part of the name before the first dash, then
     * the part after it, each matched to an area's name without regard to case or spacing. A part that
     * matches no area, or two, gives none, and so does a name that gives neither part one.
     *
     * @param  string  $groupName  The group's name.
     * @param  array<int, string>  $areas  The areas' names, by their row keys.
     * @return ?int The area's row key; null for none.
     */
    public static function areaNamed(string $groupName, array $areas): ?int
    {
        $plain = static fn (string $text): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
        $byName = [];
        foreach ($areas as $id => $name) {
            $byName[$plain($name)][] = $id;
        }
        $dash = mb_strpos($groupName, self::NAME_DASH);
        $parts = $dash === false ? [$groupName] : [mb_substr($groupName, 0, $dash), mb_substr($groupName, $dash + mb_strlen(self::NAME_DASH))];
        foreach ($parts as $part) {
            $matches = $byName[$plain($part)] ?? [];
            if (count($matches) === 1) {
                return $matches[0];
            }
        }

        return null;
    }

    /**
     * Grant what the groups of the people of a run bring, list who left a group, and note each group for
     * the comparison.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name, which the map is kept under.
     * @param  list<ImportedRecord>  $people  The records of people read.
     * @param  list<ImportedRecord>  $groups  The source's groups read; empty where it gives none.
     * @param  ImportTally  $tally  What the run has done.
     * @param  bool  $wholeRun  Whether the run read the whole source, so who left a group is revoked: false for one person, and for an incremental run.
     */
    public function placeAll(int $pluginId, string $sourceName, array $people, array $groups, ImportTally $tally, bool $wholeRun): void
    {
        $map = $this->certificationMap($pluginId, $sourceName);
        $today = $this->holdings->today();
        $names = [];
        foreach ($groups as $group) {
            $names[$group->externalId] = ImportFields::text($group->fields, ImportFields::NAME) ?? $group->externalId;
        }
        $map = $this->makeFor($pluginId, $groups, $map, $tally);
        /** @var array<string, list<?int>> $members The people each group holds, by the source's id for it: a person here, or null for one not placed. */
        $members = array_fill_keys(array_map(strval(...), array_keys($names)), []);
        /** @var array<int, array<int, true>> $wanted The certifications each person placed is in a group for, by row key. */
        $wanted = [];
        /** @var array<int, string> $records The source's id of the record each person placed was met by. */
        $records = [];
        /** @var array<int, true> $byHand The people listed for a holding revoked here by hand. */
        $byHand = [];
        foreach ($people as $record) {
            $imported = ImportedPerson::from($record);
            if (is_string($imported)) {
                continue;
            }
            $link = $this->links->find($pluginId, ImportLinkType::Person, $imported->externalId);
            $person = $link === null ? null : Person::query()->whereKey($link->localId())->first();
            foreach (array_keys($imported->groups) as $group) {
                $members[(string) $group][] = $person?->id;
            }
            if ($person === null) {
                // The person's own record is listed as not placed already.
                continue;
            }
            $records[$person->id] ??= $imported->externalId;
            $wanted[$person->id] ??= [];
            foreach ($this->startDays($sourceName, $imported, $person, $map, $names, $today, $tally) as $certificationId => [$certification, $day]) {
                $wanted[$person->id][$certificationId] = true;
                $made = $this->holdings->grantFromImport($person, $certification, $day);
                if ($made instanceof Refusal) {
                    $tally->unplaced(ImportTally::GROUP_TYPE, $imported->externalId, $made->message, false, $person->id, new LineDetails(self::groupOf($imported, $map, $names, $certificationId), null, PluginReferenceType::Certification, $certificationId, 'Correct it here', ImportStepPlace::Here));

                    continue;
                }
                if (! $made && ! isset($byHand[$person->id]) && $this->revokedByHand($person, $certification)) {
                    $byHand[$person->id] = true;
                    $tally->difference(ImportTally::GROUP_TYPE, $imported->externalId, self::REVOKED_BY_HAND, $person->id, new LineDetails(step: SessionImport::NOTHING_TO_DO));
                }
                $tally->count($made ? ImportOutcome::Made : ImportOutcome::Unchanged);
            }
        }
        if ($wholeRun && $groups !== []) {
            $this->revokeWhoLeft($map, $wanted, $records, $tally);
        }
        if ($wholeRun) {
            $this->noteGroups($map, $this->markedAsNone($sourceName), $names, $members, $tally);
            if ($groups !== []) {
                foreach ($this->links->notAmong($pluginId, ImportLinkType::Certification, array_map(static fn (ImportedRecord $group): string => $group->externalId, $groups)) as $gone) {
                    $tally->difference(ImportTally::GROUP_TYPE, $gone->source_reference, 'The source no longer gives this group, so the certification made from it was revoked for everyone the import granted it to; the certification stays.', details: new LineDetails(recordType: PluginReferenceType::Certification, recordId: $gone->localId(), step: 'Delete the certification here if it is not wanted', stepAt: ImportStepPlace::Here));
                }
            }
        }
    }

    /**
     * The name of the first of a person's groups that stands for a certification; null where none does.
     *
     * @param  ImportedPerson  $imported  The person's record.
     * @param  array<string, list<Certification>>  $map  The certifications each group stands for.
     * @param  array<string, string>  $names  Each group's name, by its id.
     * @param  int  $certificationId  The certification's row key.
     */
    private static function groupOf(ImportedPerson $imported, array $map, array $names, int $certificationId): ?string
    {
        foreach (array_keys($imported->groups) as $group) {
            foreach ($map[(string) $group] ?? [] as $certification) {
                if ($certification->id === $certificationId) {
                    return $names[(string) $group] ?? (string) $group;
                }
            }
        }

        return null;
    }

    /**
     * Whether a person holds a certification only as revoked, and a person or a key revoked one of their
     * holdings of it, or the system did for another reason than leaving a group at the source.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     */
    private function revokedByHand(Person $person, Certification $certification): bool
    {
        $held = CertificationHolding::query()->where('person_id', $person->id)->where('certification_id', $certification->id);
        if ((clone $held)->whereNull('revoked_at')->exists()) {
            return false;
        }

        return $held->whereNotNull('revoked_at')->where(static fn (EloquentBuilder $other): EloquentBuilder => $other->whereNotNull('revoked_by_person_id')
            ->orWhereNotNull('revoked_by_integration_key_id')->orWhere('revocation_reason', '<>', self::LEFT_GROUP_REASON))->exists();
    }

    /**
     * Make a certification for each group the source gave that the map does not name and no link names,
     * link it, count it and list it; the map with each made in its group's place.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<ImportedRecord>  $groups  The source's groups read.
     * @param  array<string, list<Certification>>  $map  The certifications each group stands for.
     * @param  ImportTally  $tally  What the run has done.
     * @return array<string, list<Certification>>
     */
    private function makeFor(int $pluginId, array $groups, array $map, ImportTally $tally): array
    {
        $areas = null;
        foreach ($groups as $group) {
            if (array_key_exists($group->externalId, $map)) {
                continue;
            }
            $name = mb_substr(ImportFields::text($group->fields, ImportFields::NAME) ?? $group->externalId, 0, self::NAME_MAX);
            $description = ImportFields::text($group->fields, ImportFields::DESCRIPTION) ?? '';
            $description = mb_substr((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $description), 0, self::DESCRIPTION_MAX);
            if ($areas === null) {
                $areas = [];
                foreach ($this->areas->listQuery(null, null, null)->get(['id', 'public_id', 'name']) as $area) {
                    $areas[$area->id] = $area;
                }
            }
            $areaId = self::areaNamed($name, array_map(static fn (Area $area): string => $area->name, $areas));
            $areaPublicId = $areaId === null ? null : $areas[$areaId]->public_id;
            $made = $this->connections->connection()->transaction(function () use ($pluginId, $group, $name, $description, $areaPublicId): Certification {
                $area = $areaPublicId === null ? null : $this->areas->inUseForUpdate($areaPublicId);
                $certification = $this->certifications->create(new CertificationDetails($name, $description, $area, null, 0, 0, [], null, null));
                $this->links->link($pluginId, ImportLinkType::Certification, $group->externalId, $certification->id);

                return $certification;
            });
            $map[$group->externalId] = [$made];
            $tally->count(ImportOutcome::Made);
            $tally->madeCertification();
            $areaName = $made->area_id === null ? null : ($areas[$made->area_id]->name ?? null);
            $where = $areaName === null ? ', of no area' : ", in {$areaName}";
            $tally->difference(ImportTally::GROUP_TYPE, $group->externalId, "A certification named {$made->name} was made for this group and linked to it{$where}.", details: new LineDetails($name, null, PluginReferenceType::Certification, $made->id, 'Look at whether the group is a certification at all; if not, delete it and mark the group with an empty entry in the certification map', ImportStepPlace::Here));
        }

        return $map;
    }

    /**
     * The certifications one person's groups stand for, each with the day its period would start: the
     * earliest the source gives among the groups that stand for it, or the run's day for a group it gives
     * none for. A group whose day is not a day brings nothing, and is listed.
     *
     * @param  string  $sourceName  The source's name, where a day is corrected.
     * @param  ImportedPerson  $imported  The person's record.
     * @param  Person  $person  The person here.
     * @param  array<string, list<Certification>>  $map  The certifications each group stands for.
     * @param  array<string, string>  $names  Each group's name, by its id.
     * @param  string  $today  The run's day, `Y-m-d`.
     * @param  ImportTally  $tally  What the run has done.
     * @return array<int, array{0: Certification, 1: string}> By the certification's row key.
     */
    private function startDays(string $sourceName, ImportedPerson $imported, Person $person, array $map, array $names, string $today, ImportTally $tally): array
    {
        $days = [];
        foreach ($imported->groups as $group => $since) {
            $group = (string) $group;
            $certifications = $map[$group] ?? [];
            if ($certifications === []) {
                continue;
            }
            $day = ImportFields::day(['since' => $since], 'since') ?? $today;
            if ($day === false) {
                $name = $names[$group] ?? $group;
                $tally->unplaced(ImportTally::GROUP_TYPE, $imported->externalId, "Its first day in the group {$name} is not a day, so the certifications that group stands for are not granted from it.", false, $person->id, new LineDetails(name: $name, step: "Correct the day at {$sourceName}", stepAt: ImportStepPlace::Source));

                continue;
            }
            foreach ($certifications as $certification) {
                if (! isset($days[$certification->id]) || $day < $days[$certification->id][1]) {
                    $days[$certification->id] = [$certification, $day];
                }
            }
        }

        return $days;
    }

    /**
     * Revoke each holding of a certification the map names whose last grant is the import's, of a person
     * placed who is in no group that stands for it now, as the system with {@see LEFT_GROUP_REASON} (CERT-12):
     * its hook goes nowhere under the import's actor, and what a revoke sets off here runs as for any. Each
     * person is listed once, and the line names no certification, since what a person holds is theirs to see
     * (SEC-10). A holding granted by hand or by a session since is this system's, and is left.
     *
     * @param  array<string, list<Certification>>  $map  The certifications each group stands for.
     * @param  array<int, array<int, true>>  $wanted  The certifications each person placed is in a group for.
     * @param  array<int, string>  $records  The source's id of each person placed.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function revokeWhoLeft(array $map, array $wanted, array $records, ImportTally $tally): void
    {
        $mapped = self::certificationIds($map);
        if ($mapped === [] || $wanted === []) {
            return;
        }
        $listed = [];
        $held = CertificationHolding::query()
            ->whereIn('person_id', array_keys($wanted))
            ->whereIn('certification_id', $mapped)
            ->whereNull('revoked_at')
            ->whereExists(static function (Builder $grants): void {
                $grants->selectRaw('1')->from('certification_grants')
                    ->whereColumn('certification_grants.certification_holding_id', 'certification_holdings.id')
                    ->where('certification_grants.method', GrantMethod::Import->value)
                    ->whereRaw('certification_grants.id = (select max(g.id) from certification_grants g where g.certification_holding_id = certification_holdings.id)');
            })
            ->orderBy('id')
            ->get();
        foreach ($held as $holding) {
            if (isset($wanted[$holding->person_id][$holding->certification_id])) {
                continue;
            }
            $this->holdings->revoke($holding, ActedBy::system(), self::LEFT_GROUP_REASON);
            $tally->count(ImportOutcome::Changed);
            if (isset($listed[$holding->person_id])) {
                continue;
            }
            $listed[$holding->person_id] = true;
            $tally->difference(ImportTally::GROUP_TYPE, $records[$holding->person_id], self::REVOKED, $holding->person_id, new LineDetails(step: SessionImport::NOTHING_TO_DO));
        }
    }

    /**
     * Note each group for the comparison, those the source gave first and then any its people named that it
     * did not: how many records of people put someone in it, and for a mapped group how many of those placed
     * here hold, not revoked, every certification it stands for.
     *
     * @param  array<string, list<Certification>>  $map  The certifications each group stands for.
     * @param  array<string, true>  $marked  The groups the map marks with an empty entry, as standing for no certification.
     * @param  array<string, string>  $names  Each group's name, by its id.
     * @param  array<string, list<?int>>  $members  The people each group holds, placed or not.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function noteGroups(array $map, array $marked, array $names, array $members, ImportTally $tally): void
    {
        $placed = [];
        foreach ($members as $people) {
            foreach ($people as $personId) {
                if ($personId !== null) {
                    $placed[$personId] = true;
                }
            }
        }
        $holds = [];
        $mapped = self::certificationIds($map);
        if ($placed !== [] && $mapped !== []) {
            foreach (CertificationHolding::query()->whereIn('person_id', array_keys($placed))->whereIn('certification_id', $mapped)->whereNull('revoked_at')->get(['person_id', 'certification_id']) as $holding) {
                $holds[$holding->person_id][$holding->certification_id] = true;
            }
        }
        foreach ($members as $group => $people) {
            $group = (string) $group;
            $certifications = $map[$group] ?? [];
            $here = 0;
            foreach ($certifications === [] ? [] : array_unique(array_filter($people, static fn (?int $personId): bool => $personId !== null)) as $personId) {
                $all = true;
                foreach ($certifications as $certification) {
                    $all = $all && isset($holds[$personId][$certification->id]);
                }
                $here += $all ? 1 : 0;
            }
            $none = array_key_exists($group, $map) && $certifications === [];
            $tally->group($names[$group] ?? $group, $certifications !== [], count($people), $here, $none && isset($marked[$group]), $none && ! isset($marked[$group]));
        }
    }

    /**
     * The groups the map marks with an empty entry, as standing for no certification, by the source's id
     * for each.
     *
     * @param  string  $sourceName  The source's name, which the map is kept under.
     * @return array<string, true>
     */
    private function markedAsNone(string $sourceName): array
    {
        $map = $this->settings->structured(ImportSettings::CERTIFICATION_MAP)[$sourceName] ?? [];
        $marked = [];
        foreach (is_array($map) ? $map : [] as $group => $certificationIds) {
            if ($certificationIds === []) {
                $marked[(string) $group] = true;
            }
        }

        return $marked;
    }

    /**
     * The row keys of every certification the map names, each once.
     *
     * @param  array<string, list<Certification>>  $map  The certifications each group stands for.
     * @return list<int>
     */
    private static function certificationIds(array $map): array
    {
        $ids = [];
        foreach ($map as $certifications) {
            foreach ($certifications as $certification) {
                $ids[$certification->id] = $certification->id;
            }
        }

        return array_values($ids);
    }
}
