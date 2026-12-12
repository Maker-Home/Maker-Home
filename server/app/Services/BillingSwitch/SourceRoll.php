<?php

declare(strict_types=1);

namespace App\Services\BillingSwitch;

use App\Contracts\Memberships\MembershipImportFreshness;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\HouseholdRepository;
use App\Enums\BillingSwitch\SourceRollJudgedBy;
use App\Enums\BillingSwitch\SourceRollWanted;
use App\Enums\Integrations\ImportSourceAbility;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipStatus;
use App\Models\Imports\ImportedMembershipRecord;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\People\Household;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Services\Imports\ImportedMembershipRecords;
use App\Services\Imports\ImportLinks;
use App\Services\Imports\ImportRuns;
use App\Services\Memberships\MembershipDays;
use App\Support\BillingSwitch\SourceRollEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\PersonStatus;
use App\Support\Tasks\SourceRollDetails;

/**
 * The one decider of what the import source should show of each person a membership this system bills
 * covers, while the source's roll is still read (docs/design.md MIG-42, MIG-26, P6), and whether their
 * record there shows otherwise. The doors there open person by person, so each person is judged alone:
 * the holder of a membership of one person, and everyone with a place now in the household a family
 * membership covers.
 *
 * A person is wanted in force there while they stand good or in grace here, by the memberships part's
 * own answer for a person ({@see MembershipStatuses::getPersonStatusesNow()}), which holds them at pending
 * for an agreement not signed and stands them suspended while they are; and not in force there
 * otherwise. This class decides no standing itself. One wanted in force whom no source links to, and who
 * has no record there, is wanted added. A person is judged under the membership their standing comes
 * from, so a person covered twice is judged once, and one whose standing comes from a membership the
 * source bills is left to the source.
 *
 * A person is judged by their own records at the source: the records linked to the membership whose
 * person is one of theirs. Where the source keeps one record for the whole household, a person with
 * none of their own is judged by the records that write the membership, the payer's; so is a holder or
 * payer the source does not link. A household's member who is not linked and has no record is added.
 * Each answer says whose records they are judged by. Their record shows otherwise where they are wanted in force and none of the records is in force, or
 * the source's last paid day is before the last day paid here, or on it while they are in grace, since
 * a level's overdue setting at the source lapses a member whose day has passed; where they are wanted
 * not in force and one of the records is in force; and wherever they are wanted added.
 *
 * A membership the source bills is never answered, and nothing is answered when no import source that
 * reads memberships is in use. Nothing is stored: each answer is worked out when asked, in a fixed number
 * of statements however many memberships, households and people are asked about, a few for each source.
 */
final readonly class SourceRoll
{
    /**
     * @param  ImportRuns  $runs  The import sources in use.
     * @param  ImportLinks  $links  Which records each person and each membership is linked to.
     * @param  ImportedMembershipRecords  $records  What the source said of each record when a run last brought it.
     * @param  MembershipImportFreshness  $freshness  When a run last brought each membership.
     * @param  MembershipStatuses  $statuses  Each person's standing, and each membership's facts.
     * @param  HouseholdRepository  $households  Who has a place in each household now.
     * @param  MembershipDays  $days  Today, and the moment a day starts.
     */
    public function __construct(
        private ImportRuns $runs,
        private ImportLinks $links,
        private ImportedMembershipRecords $records,
        private MembershipImportFreshness $freshness,
        private MembershipStatuses $statuses,
        private HouseholdRepository $households,
        private MembershipDays $days,
    ) {}

    /**
     * Where each person some memberships billed here cover stands against the source's roll now, one
     * entry for each person judged under a membership asked about; none while no source that reads
     * memberships is in use.
     *
     * @param  list<Membership>  $memberships  The memberships; those the source bills are passed over.
     * @return list<SourceRollEntry>
     *
     * @throws \LogicException When a membership's household is not on file, which it never leaves.
     */
    public function of(array $memberships): array
    {
        $here = array_values(array_filter($memberships, static fn (Membership $membership): bool => $membership->billed_by === MembershipBiller::Here));
        $sources = array_values(array_filter($this->runs->sources(), static fn (InstalledPlugin $source): bool => $source->recordId !== null && $source->can(ImportSourceAbility::ReadsMemberships)));
        if ($here === [] || $sources === []) {
            return [];
        }
        [$covered, $writers] = $this->coveredBy($here);
        $keys = array_values(array_unique(array_merge(array_values($writers), ...array_values($covered))));
        /** @var array<int, Person> $people */
        $people = Person::query()->whereKey($keys)->whereNull('merged_into_person_id')->get()->keyBy('id')->all();
        $statuses = $this->statuses->getPersonStatusesNow(array_values($people));
        $details = $this->statuses->getDetailsByMembership($here);
        $brought = $this->freshness->getLastImportedAtByBiller($here);
        [$references, $linked] = $this->sourceRecords($sources, $here, $keys);
        $today = $this->days->today();
        $entries = [];
        foreach ($here as $membership) {
            foreach ($covered[$membership->id] as $personKey) {
                $person = $people[$personKey] ?? null;
                $status = $statuses[$personKey] ?? null;
                if ($person === null || $status === null || ($status->membership !== null && $status->membership->id !== $membership->id)) {
                    continue;
                }
                [$records, $judgedBy] = $this->recordsOf($linked[$membership->id] ?? [], $references, $personKey, $writers[$membership->id], $membership->household_id !== null);
                $entries[] = $this->entryOf($membership, $person, $status, $records, $judgedBy, isset($references[$personKey]), $details[$membership->id], $brought[$membership->id] ?? null, $today);
            }
        }

        return $entries;
    }

    /**
     * Who each membership covers now, and whose records write it at the source: its holder for one of one
     * person; for one that covers a household, everyone with a place in it now, and its payer now.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array{0: array<int, list<int>>, 1: array<int, int>} The people's row keys each covers, and the row key of the one whose records write it, both by the memberships' row keys.
     *
     * @throws \LogicException When a household is not on file.
     */
    private function coveredBy(array $memberships): array
    {
        $householdKeys = array_values(array_unique(array_filter(array_map(static fn (Membership $membership): ?int => $membership->household_id, $memberships))));
        $payers = Household::query()->whereKey($householdKeys)->pluck('payer_person_id', 'id')->all();
        $places = $this->households->getMembersByHousehold($householdKeys);
        $covered = [];
        $writers = [];
        foreach ($memberships as $membership) {
            if ($membership->household_id === null) {
                $covered[$membership->id] = [$membership->person_id];
                $writers[$membership->id] = $membership->person_id;

                continue;
            }
            $covered[$membership->id] = array_values(array_unique(array_map(static fn (HouseholdMember $place): int => $place->person_id, $places[$membership->household_id] ?? [])));
            $writers[$membership->id] = (int) ($payers[$membership->household_id] ?? throw new \LogicException('A membership\'s household is always on file.'));
        }

        return [$covered, $writers];
    }

    /**
     * The records of people each person is linked to, and the records of memberships linked to each
     * membership with the person each is of, as each source's last run brought them; each id is prefixed
     * with its source's plugin record, so two sources never share one.
     *
     * @param  list<InstalledPlugin>  $sources  The sources that read memberships.
     * @param  list<Membership>  $memberships  The memberships.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array{0: array<int, list<string>>, 1: array<int, list<array{person: ?string, record: ?ImportedMembershipRecord}>>} By the people's and the memberships' row keys.
     */
    private function sourceRecords(array $sources, array $memberships, array $personKeys): array
    {
        $membershipKeys = array_map(static fn (Membership $membership): int => $membership->id, $memberships);
        $references = [];
        $linked = [];
        foreach ($sources as $source) {
            $pluginId = (int) $source->recordId;
            foreach ($this->links->personReferencesOf($pluginId, $personKeys) as $personKey => $theirs) {
                foreach ($theirs as $reference) {
                    $references[$personKey][] = $pluginId.':'.$reference;
                }
            }
            $links = $this->links->toMemberships($pluginId, $membershipKeys);
            $kept = $this->records->ofEach($pluginId, array_values(array_unique(array_map(static fn (ImportLink $link): string => $link->source_reference, $links))));
            foreach ($links as $link) {
                $person = $this->links->personReferenceOf($link);
                $linked[(int) $link->membership_id][] = ['person' => $person === null ? null : $pluginId.':'.$person, 'record' => $kept[$link->source_reference] ?? null];
            }
        }

        return [$references, $linked];
    }

    /**
     * The records a person is judged by, and whose they are: their own among those linked to the
     * membership, the person's. Where they have none and are linked to the source or write the membership,
     * those that write it: every one of a membership of one person, the person's; and for a household's
     * those of its payer, or every one while the source does not link its payer, the household's. None
     * otherwise, and then nobody's.
     *
     * @param  list<array{person: ?string, record: ?ImportedMembershipRecord}>  $linked  The membership's linked records.
     * @param  array<int, list<string>>  $references  The records of people each person is linked to.
     * @param  int  $personKey  The person's row key.
     * @param  int  $writer  The row key of the one whose records write the membership.
     * @param  bool  $household  Whether the membership covers a household.
     * @return array{0: list<?ImportedMembershipRecord>, 1: ?SourceRollJudgedBy} The records, null for a linked record no run kept; and whose they are, null where there are none.
     */
    private function recordsOf(array $linked, array $references, int $personKey, int $writer, bool $household): array
    {
        $own = array_values(array_filter($linked, static fn (array $one): bool => $one['person'] !== null && in_array($one['person'], $references[$personKey] ?? [], true)));
        $judgedBy = SourceRollJudgedBy::Person;
        if ($own === [] && (isset($references[$personKey]) || $personKey === $writer)) {
            $own = ! $household || ! isset($references[$writer]) ? $linked : array_values(array_filter($linked, static fn (array $one): bool => $one['person'] === null || in_array($one['person'], $references[$writer], true)));
            $judgedBy = $household ? SourceRollJudgedBy::Household : SourceRollJudgedBy::Person;
        }

        return [array_map(static fn (array $one): ?ImportedMembershipRecord => $one['record'], $own), $own === [] ? null : $judgedBy];
    }

    /**
     * The entry of one person under one membership.
     *
     * @param  Membership  $membership  The membership.
     * @param  Person  $person  The person.
     * @param  PersonStatus  $status  Where the person stands now.
     * @param  list<?ImportedMembershipRecord>  $records  The records they are judged by.
     * @param  ?SourceRollJudgedBy  $judgedBy  Whose those records are; null where there are none.
     * @param  bool  $linked  Whether a source links a record of people to them.
     * @param  MembershipDetails  $details  The membership's facts.
     * @param  ?\DateTimeImmutable  $brought  When a run last brought the membership; null for never.
     * @param  string  $today  Today, `Y-m-d`.
     */
    private function entryOf(Membership $membership, Person $person, PersonStatus $status, array $records, ?SourceRollJudgedBy $judgedBy, bool $linked, MembershipDetails $details, ?\DateTimeImmutable $brought, string $today): SourceRollEntry
    {
        $inForce = $status->status === MembershipStatus::Good || $status->status === MembershipStatus::Grace;
        $wanted = match (true) {
            ! $inForce => SourceRollWanted::NotInForce,
            $records === [] && ! $linked => SourceRollWanted::Added,
            default => SourceRollWanted::InForce,
        };
        $kept = array_values(array_filter($records, static fn (?ImportedMembershipRecord $record): bool => $record !== null));
        $shownInForce = array_filter($kept, static fn (ImportedMembershipRecord $record): bool => $record->in_force) !== [];
        $days = array_values(array_filter(array_map(static fn (ImportedMembershipRecord $record): ?string => $record->paid_through, $kept), static fn (?string $day): bool => $day !== null));
        $sourcePaidThrough = $days === [] || count($days) !== count($records) ? null : min($days);
        $paidThroughHere = $details->paidThrough();
        $behind = $sourcePaidThrough !== null && $paidThroughHere !== null
            && ($sourcePaidThrough < $paidThroughHere || ($status->status === MembershipStatus::Grace && $sourcePaidThrough === $paidThroughHere));
        $outOfStep = match ($wanted) {
            SourceRollWanted::Added => true,
            SourceRollWanted::NotInForce => $shownInForce,
            SourceRollWanted::InForce => ! $shownInForce || $behind,
        };

        return new SourceRollEntry(
            $membership,
            $person,
            new SourceRollDetails($membership->publicId(), $wanted, $sourcePaidThrough, $paidThroughHere, $judgedBy),
            $outOfStep,
            $this->since($membership, $details, $brought, $today),
        );
    }

    /**
     * Since when a place against the roll has held: the later of the start of the last day, up to today,
     * on which the membership's own standing changed, and the end of the run that last brought its
     * records; the start of the day it was switched, for one with neither.
     *
     * @param  Membership  $membership  The membership.
     * @param  MembershipDetails  $details  Its facts.
     * @param  ?\DateTimeImmutable  $brought  When a run last brought it; null for never.
     * @param  string  $today  Today, `Y-m-d`.
     */
    private function since(Membership $membership, MembershipDetails $details, ?\DateTimeImmutable $brought, string $today): \DateTimeImmutable
    {
        $changed = null;
        $before = null;
        foreach ($details->boundaryDays() as $day) {
            if ($day > $today) {
                break;
            }
            $stands = $details->getStatusOn($day, false);
            if ($stands !== $before) {
                $changed = $day;
            }
            $before = $stands;
        }
        $moments = array_values(array_filter([$changed === null ? null : $this->days->startOf($changed), $brought]));

        return $moments === [] ? $this->days->startOf($membership->biller_since) : max($moments);
    }
}
