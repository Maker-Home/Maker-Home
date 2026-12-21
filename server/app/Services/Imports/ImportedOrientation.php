<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Integrations\ImportType;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Certifications\Certification;
use App\Models\Imports\ImportedMembershipRecord;
use App\Models\People\Person;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Support\Imports\ImportedPerson;
use App\Support\Imports\ImportTally;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\JoinClause;

/**
 * Records the orientation as completed for each member an import brings (docs/design.md MIG-24, MEM-22), so a
 * member of long standing is not shown as one who has still to come to it. The orientation is what entering
 * requires: the certifications in use that an area at the top marks as required
 * ({@see Certifications::requiredToEnterInUse()}), which the onboarding tool grants and which a person's
 * Getting started card counts as completed once they hold each. Nothing of it is custom: which certifications
 * those are is the areas' own setting.
 *
 * Who: each person a run places who is a member now, in good standing or in
 * grace (MEM-6), as the people sets say. Each certification entering requires that they never held is granted
 * as an import grants one ({@see CertificationHoldings::grantFromImport()}): by the method `import`, by
 * nobody, with no requirement asked, its period starting on the first day the source says the person ever
 * became a member, as the source's records of their memberships keep it ({@see ImportedMembershipRecord}),
 * else today. Where the holding then stands is worked out as any holding's is. A person who holds or ever
 * held one is left as they are for it, so a second run grants nothing again and nothing revoked is given
 * back. A certification that carries permissions is never granted by an import (PRM-7), and is listed once.
 * Nothing is announced (MIG-22). A person who joins here goes through the orientation itself, and the members
 * brought before this rule are given it by `mh oneoff grant-starting-certifications`.
 */
final readonly class ImportedOrientation
{
    /** What a run lists, once, of a certification entering requires that it may not grant. */
    private const string NOT_GRANTED = 'Members brought by the import are not given the orientation\'s %s: %s';

    /**
     * @param  Certifications  $certifications  What entering requires.
     * @param  CertificationHoldings  $holdings  Grants each, as an import grants one, and the organization's today.
     * @param  PeopleSets  $sets  Who is a member now.
     * @param  ImportLinks  $links  The person a source's record is linked to, and the people an import brought.
     * @param  ConnectionResolverInterface  $connections  Each person's transaction. Its default connection is asked at each call.
     */
    public function __construct(
        private Certifications $certifications,
        private CertificationHoldings $holdings,
        private PeopleSets $sets,
        private ImportLinks $links,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Record the orientation as completed for each person a run's records of people lead to who is a member
     * now, once every person and membership of the run is placed.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<ImportedRecord>  $people  The records of people read.
     * @param  ImportTally  $tally  What the run has done: each certification granted is counted made.
     */
    public function placeAll(int $pluginId, array $people, ImportTally $tally): void
    {
        $required = $this->required();
        if ($required === []) {
            return;
        }
        $members = $this->memberKeys();
        $placed = [];
        foreach ($people as $record) {
            $imported = ImportedPerson::from($record);
            if (is_string($imported)) {
                continue;
            }
            $link = $this->links->find($pluginId, ImportLinkType::Person, $imported->externalId);
            if ($link !== null && isset($members[$link->localId()])) {
                $placed[$link->localId()] = true;
            }
        }
        $keys = array_keys($placed);
        $days = $this->startedOn($keys);
        foreach (Person::query()->whereKey($keys)->orderBy('id')->get()->all() as $person) {
            [$granted, $refusals] = $this->complete($person, $required, $days[$person->id] ?? null);
            for ($made = 0; $made < $granted; $made++) {
                $tally->count(ImportOutcome::Made);
            }
            foreach ($refusals as $name => $refusal) {
                $tally->differenceOnce(ImportType::People->value, '', sprintf(self::NOT_GRANTED, $name, $refusal->message));
            }
        }
    }

    /**
     * The certifications entering requires, in use: what the orientation grants.
     *
     * @return list<Certification>
     */
    private function required(): array
    {
        return $this->certifications->requiredToEnterInUse();
    }

    /**
     * Grant a person each certification of the orientation's that they never held, in one transaction of
     * their own, as an import grants one, its period starting on a day.
     *
     * @param  Person  $person  The person, a member now.
     * @param  list<Certification>  $required  What the orientation grants.
     * @param  ?string  $day  The first day of the period, `Y-m-d`; null, or a day after today, for today.
     * @return array{0: int, 1: array<string, Refusal>} How many were granted, and the refusal of each certification that may not be granted, by its name.
     */
    private function complete(Person $person, array $required, ?string $day): array
    {
        $today = $this->holdings->today();
        $startsOn = $day === null || $day > $today ? $today : $day;

        return $this->connections->connection()->transaction(function () use ($person, $required, $startsOn): array {
            $granted = 0;
            $refusals = [];
            foreach ($required as $certification) {
                $made = $this->holdings->grantFromImport($person, $certification, $startsOn);
                if ($made instanceof Refusal) {
                    $refusals[$certification->name] = $made;
                } elseif ($made) {
                    $granted++;
                }
            }

            return [$granted, $refusals];
        });
    }

    /**
     * The first day the source says each person ever became a member, by the person's row key: the earliest
     * of the source's records of their memberships, through the person's live link of the same source. A
     * person of whom no record gives one is left out. One statement.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, string> Each day, `Y-m-d`.
     */
    private function startedOn(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        $rows = ImportedMembershipRecord::query()
            ->join('import_links', static function (JoinClause $join): void {
                $join->on('import_links.plugin_id', '=', 'imported_membership_records.plugin_id')
                    ->on('import_links.source_reference', '=', 'imported_membership_records.person_reference');
            })
            ->where('import_links.type', ImportLinkType::Person->value)
            ->whereNull('import_links.ended_at')
            ->whereIn('import_links.person_id', array_values(array_unique($personKeys)))
            ->whereNotNull('imported_membership_records.member_since')
            ->groupBy('import_links.person_id')
            ->selectRaw('import_links.person_id AS person_key, MIN(imported_membership_records.member_since) AS first_day')
            ->toBase()
            ->get()
            ->all();
        $days = [];
        foreach ($rows as $row) {
            /** @var object{person_key: int|string, first_day: string} $row */
            $days[(int) $row->person_key] = substr((string) $row->first_day, 0, 10);
        }

        return $days;
    }

    /**
     * Who is a member now, in good standing or in grace, by row key.
     *
     * @return array<int, true>
     */
    private function memberKeys(): array
    {
        $keys = [];
        foreach ($this->sets->people(new PeopleSetChoice(PeopleSetKey::GoodStandingOrGrace)) as $person) {
            $keys[$person->id] = true;
        }

        return $keys;
    }
}
