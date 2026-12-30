<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\HouseholdRepository;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PluginReferenceType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PeriodSource;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipPlans;
use App\Services\Memberships\PeriodCorrections;
use App\Support\Imports\ImportedMembership;
use App\Support\Imports\ImportTally;
use App\Support\Imports\LineDetails;
use App\Support\Imports\RecordRefused;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Places a source's memberships through the memberships part's writer, as the import, each record in a transaction of its own (MIG-2, MIG-3, MIG-14, MIG-25).
 *
 * A record is found by its link first; with none, its person must be placed and its plan must map to a
 * plan here or to one a run made, else it is listed as not placed with why. On a plan that covers a
 * household each member brings a record of the one membership: all are linked to it, its spans come from
 * the payer's record alone, whoever pays now, and the payers' records are placed first, so a member's
 * record whose household has no membership yet waits. A membership this system bills is left and counted
 * refused (MIG-25). A span once recorded is never changed: a last paid day moved earlier is a correction of
 * every span that reads later, never below the span's own first day, and one moved later a span of its
 * own; a record that gives no first day is brought as what the import itself saw, from the day of the run,
 * so no paid day before the first run is claimed and no lapse is filled in. A person who changes level
 * brings a new record, and the membership their old record led to is ended on the day before the new
 * record's first day, or before the run, with its links ended as moved. Only a record the source has in
 * force is a membership: one switched off opens nothing, writes no span and is counted, and one linked to a
 * membership the source bills ends it at once, on the day before the run or the last paid day where that is
 * earlier, so it reads ended and never in grace, unless another record read in the run that leads to it is
 * in force. A whole run ends in the same way a membership the source bills that no record read leads to,
 * its links ended as gone, and leaves one this system bills, listed (MIG-3, MIG-25). What the source says of
 * every record is kept beside it, and nothing here reads the first day joined or whether it renews
 * automatically.
 */
final readonly class MembershipImport
{
    /** The step of a membership this system bills that the source ended. */
    private const string END_IT_HERE = 'End it here if it should end';

    /** The step of a line whose holder is not placed. */
    private const string LINK_THE_PERSON_FIRST = "Link the person's record here first";

    /** The step of a record whose plan maps to none here. */
    private const string NAME_A_PLAN = 'Name a plan for it in the plan map';

    /** The step of a write refused here. */
    private const string CORRECT_IT_HERE = 'Correct it here';

    /**
     * @param  ConnectionResolverInterface  $connections  Each record's transaction. Its default connection is asked at each call.
     * @param  MembershipRepository  $memberships  Opens memberships and records their spans.
     * @param  HouseholdRepository  $households  The household a family plan covers.
     * @param  ImportLinks  $links  The links.
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @param  ImportedMembershipRecords  $records  What the source says of each record, kept.
     * @param  MembershipPlans  $membershipPlans  The plan each membership is on today.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private MembershipRepository $memberships,
        private HouseholdRepository $households,
        private ImportLinks $links,
        private MembershipDays $days,
        private ImportedMembershipRecords $records,
        private MembershipPlans $membershipPlans,
    ) {}

    /**
     * Place every record of memberships a run read: those of a household's members after the rest, so a
     * household's membership is placed from its payer's record before its members' are linked to it;
     * then end what the people who moved to another plan held on the old one, and for a whole run what no
     * record read leads to.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name, which a step done there names.
     * @param  list<ImportedRecord>  $records  The records, in the source's order.
     * @param  array<string, Plan>  $planMap  The source's plans mapped to plans here.
     * @param  ImportTally  $tally  What the run has done.
     * @param  array<string, string>  $noPlan  Why each of the source's plans that maps to none gives none, by the source's id for it, where that is known.
     * @param  bool  $wholeSource  Whether the run read the whole source, so what it did not give is ended.
     */
    public function placeAll(int $pluginId, string $sourceName, array $records, array $planMap, ImportTally $tally, array $noPlan = [], bool $wholeSource = false): void
    {
        $inForce = [];
        foreach ($records as $record) {
            $imported = ImportedMembership::from($record);
            if (is_string($imported)) {
                continue;
            }
            $this->records->keep($pluginId, $imported);
            if ($imported->inForce) {
                $inForce[$imported->externalId] = true;
            }
        }
        $written = [];
        $placed = [];
        $members = [];
        foreach ($records as $record) {
            if (! $this->place($pluginId, $sourceName, $record, $planMap, $tally, false, $written, $placed, $inForce, $noPlan)) {
                $members[] = $record;
            }
        }
        foreach ($members as $record) {
            $this->place($pluginId, $sourceName, $record, $planMap, $tally, true, $written, $placed, $inForce, $noPlan);
        }
        $this->endMoved($pluginId, $written, $placed, $tally);
        if ($wholeSource) {
            $this->endGone($pluginId, $tally);
        }
    }

    /**
     * End each membership the source bills whose links a whole run did not read and that no record read
     * leads to (MIG-3): a household's membership one member's record stopped leading to is still given by
     * the others', and that record's link alone ends. It ends as one the source switched off does
     * ({@see end()}), on the day before the run, or its last paid day where that is earlier, every link that
     * led to it ending as gone, counted changed and listed by its holder, or by who pays for a household's.
     * One this system bills is listed and left. One that has ended already, or that the run ended for a move
     * to another plan, has its links ended and nothing more. A read that gave no membership ends none. While
     * the migration that lets a link end so is pending, each is listed and left.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function endGone(int $pluginId, ImportTally $tally): void
    {
        $type = ImportType::Memberships->value;
        $read = $tally->readOf(ImportType::Memberships);
        if ($read === []) {
            // A source that gives no membership at all ends none, as one that gives no plan ends no plan.
            return;
        }
        $byMembership = [];
        foreach ($this->links->notAmong($pluginId, ImportLinkType::Membership, $read) as $link) {
            $byMembership[$link->localId()][] = $link;
        }
        $ledTo = $this->stillLedTo($pluginId, array_keys($byMembership), $read);
        $yesterday = MembershipDetails::addDays($this->days->today(), -1);
        foreach ($byMembership as $membershipId => $links) {
            $membership = Membership::query()->whereKey($membershipId)->first();
            $holder = $membership === null ? null : $this->holderOf($membership);
            $reference = $links[0]->source_reference;
            $line = static fn (string $step, ?ImportStepPlace $stepAt = null): LineDetails => self::line(null, $membership?->id, $step, $stepAt);
            if (! $this->links->canEndGone()) {
                $tally->difference($type, $reference, sprintf(PeopleImport::UPGRADE_PENDING, 'this membership'), $holder, $line(SessionImport::UNTIL_UPGRADED));

                continue;
            }
            $history = $membership === null || isset($ledTo[$membershipId]) || $tally->wasEnded($membershipId)
                || ($membership->ends_on !== null && $membership->ends_on < $this->days->today());
            if (! $history && ! $membership->isInChargeElsewhere()) {
                $tally->count(ImportOutcome::Unchanged);
                $tally->difference($type, $reference, 'The source no longer gives this membership, but it is billed here, so the import leaves it.', $holder, $line(self::END_IT_HERE, ImportStepPlace::Here));

                continue;
            }
            if ($history) {
                $this->connections->connection()->transaction(function () use ($links): void {
                    foreach ($links as $link) {
                        $this->links->end($link, ImportLinkEnd::Gone);
                    }
                });

                continue;
            }
            $periods = array_values(MembershipPeriod::query()->where('membership_id', $membership->id)->get()->all());
            $ends = $this->memberships->getPaidThroughByPeriod($periods);
            // A withdrawn span is passed by, so a membership whose spans are all withdrawn reads as having none.
            $standing = array_filter($periods, static fn (MembershipPeriod $period): bool => ! PeriodCorrections::isWithdrawn($period->starts_on, $ends[$period->id]));
            $paidThrough = self::latestOf(array_values(array_map(static fn (MembershipPeriod $period): ?string => $ends[$period->id], $standing)));
            $endsOn = $paidThrough !== null && $paidThrough < $yesterday ? $paidThrough : $yesterday;
            $outcome = $this->end($membership, $endsOn, $this->links->toMemberships($pluginId, [$membership->id]), ImportLinkEnd::Gone, $tally, $reference, $holder);
            $tally->count($outcome);
            if ($outcome === ImportOutcome::Changed) {
                // The day it ended on is a field of its holder's account that a line's readers may not see (SEC-10, API-5).
                $tally->difference($type, $reference, 'The source no longer gives this membership, so it was ended here.', $holder, $line(SessionImport::NOTHING_TO_DO));
            }
        }
    }

    /**
     * The memberships among some that a record read in the run still leads to: a household's membership
     * that one member's record stopped leading to is still given by the others'.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<int>  $membershipIds  The memberships' row keys.
     * @param  list<string>  $read  The source's ids of the records read.
     * @return array<int, true> By the membership's row key.
     */
    private function stillLedTo(int $pluginId, array $membershipIds, array $read): array
    {
        $given = array_fill_keys($read, true);
        $ledTo = [];
        foreach ($this->links->toMemberships($pluginId, $membershipIds) as $link) {
            if (isset($given[$link->source_reference])) {
                $ledTo[$link->localId()] = true;
            }
        }

        return $ledTo;
    }

    /**
     * The person a membership's line names: its holder, or who pays for a household's now.
     *
     * @param  Membership  $membership  The membership.
     */
    private function holderOf(Membership $membership): ?int
    {
        if ($membership->household_id === null) {
            return $membership->person_id;
        }
        $payer = Household::query()->whereKey($membership->household_id)->value('payer_person_id');

        return is_int($payer) ? $payer : null;
    }

    /**
     * Place one record of memberships.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name.
     * @param  ImportedRecord  $record  The record.
     * @param  array<string, Plan>  $planMap  The source's plans mapped to plans here.
     * @param  ImportTally  $tally  What the run has done.
     * @param  bool  $payersPlaced  Whether every payer's record has been placed already.
     * @param  array<int, list<array{membershipId: int, startsOn: ?string, personReference: string}>>  $written  The memberships each person's records were placed on and write, with the source's id of the person's record, by the person's row key; added to.
     * @param  array<int, list<array{membershipId: int, startsOn: ?string, personReference: string}>>  $placed  The memberships each person's records were placed on, writers or not, likewise; added to.
     * @param  array<string, true>  $inForce  The source's ids of the records read in the run that are in force.
     * @param  array<string, string>  $noPlan  Why each of the source's plans that maps to none gives none, by the source's id for it, where that is known.
     * @return bool Whether it was placed or listed; false for a household member's record that waits
     *              until the payers' records are placed, of which nothing is written or counted yet.
     */
    private function place(int $pluginId, string $sourceName, ImportedRecord $record, array $planMap, ImportTally $tally, bool $payersPlaced, array &$written, array &$placed, array $inForce, array $noPlan): bool
    {
        $imported = ImportedMembership::from($record);
        if (is_string($imported)) {
            $tally->read(ImportType::Memberships, $record->externalId);
            $tally->unplaced(ImportType::Memberships->value, $record->externalId, $imported, details: self::line(null, null, "Correct it at {$sourceName}", ImportStepPlace::Source));

            return true;
        }
        $plan = $planMap[$imported->planReference] ?? null;
        $planName = $plan?->name;
        if (! $imported->inForce) {
            $this->placeNotInForce($pluginId, $imported, $plan, $tally, $inForce);

            return true;
        }
        if ($imported->startsOn !== null && ! $imported->paidThroughGiven) {
            // A record that does not carry its last paid day says nothing of it, which is never read as paid with no end.
            $tally->read(ImportType::Memberships, $record->externalId);
            $tally->unplaced(ImportType::Memberships->value, $imported->externalId, 'This membership record carries no last paid day, so nothing of it is written.', details: self::line($planName, null, 'Name the last paid day in the field map', null));
            $tally->membership($imported->externalId, $plan?->id, $this->links->find($pluginId, ImportLinkType::Membership, $imported->externalId)?->membership_id, $imported->status, $imported->personReference);

            return true;
        }
        $link = $this->links->find($pluginId, ImportLinkType::Membership, $imported->externalId);
        $membership = $link === null ? null : Membership::query()->whereKey($link->localId())->first();
        $personLink = $this->links->find($pluginId, ImportLinkType::Person, $imported->personReference);
        $holder = $personLink === null ? null : Person::query()->whereKey($personLink->localId())->first();
        if ($membership !== null && $holder !== null && $membership->household_id !== null && $this->households->findForPerson($holder)?->id !== $membership->household_id) {
            // Linked to the membership of a household its person has left: placed afresh, and the link moved (MEM-2, R207).
            $membership = null;
        }
        if ($membership !== null && $holder !== null && $membership->household_id === null && $membership->person_id !== $holder->id) {
            // Linked to one person's membership that someone else holds, as after its person's link was undone and made again: placed afresh, and the link moved (MIG-3).
            $membership = null;
        }
        if ($membership !== null && $this->endedByImport($membership)) {
            // Linked to a membership the import ended when the source switched the record off, as while the migration that ends its link is pending: switched on again, it is placed afresh.
            $membership = null;
        }
        $household = $membership === null && $holder !== null && $plan !== null && $plan->isFamilyPlan() ? $this->households->findForPerson($holder) : null;
        $pays = $household !== null && $this->households->getPayer($household)->id === $holder->id;
        $shared = $household === null ? null : $this->householdMembership($household, $plan);
        if ($household !== null && ! $pays && $shared === null && ! $payersPlaced) {
            return false;
        }
        $tally->read(ImportType::Memberships, $record->externalId);
        if ($membership !== null && $holder === null) {
            // Its person's record leads to nobody here, as when its link was undone: nothing is written from it.
            $tally->unplaced(ImportType::Memberships->value, $imported->externalId, 'The person who holds this membership is not placed.', details: self::line($planName, $membership->id, self::LINK_THE_PERSON_FIRST, null));
            $tally->membership($imported->externalId, $plan?->id, $membership->id, $imported->status, $imported->personReference);

            return true;
        }
        if ($membership !== null) {
            if ($plan === null || $this->membershipPlans->now($membership)->id !== $plan->id) {
                $tally->unplaced(ImportType::Memberships->value, $imported->externalId, $plan === null ? self::noPlan($imported, $noPlan) : 'This membership\'s plan at the source is not the plan of the membership it is linked to here.', personId: $holder->id, details: $plan === null
                    ? self::line(null, null, self::NAME_A_PLAN, null)
                    : self::line($planName, $membership->id, "Correct the plan here or at {$sourceName}", ImportStepPlace::Here));
                $tally->membership($imported->externalId, $plan?->id, $membership->id, $imported->status, $imported->personReference);

                return true;
            }
            if ($this->writerOf($membership)?->id !== $holder->id) {
                // The record of someone the membership covers who does not pay for it: never written from.
                $tally->count(ImportOutcome::Unchanged);
                $tally->membership($imported->externalId, $plan->id, $membership->id, $imported->status, $imported->personReference);
                $placed[$holder->id][] = ['membershipId' => $membership->id, 'startsOn' => $imported->startsOn, 'personReference' => $imported->personReference];

                return true;
            }
            $this->settle($tally, $plan, $imported, fn (): array => $this->update($pluginId, $imported, $membership, true), $holder, $written, $holder, $placed, $membership);

            return true;
        }
        if ($holder === null || $plan === null) {
            $tally->unplaced(ImportType::Memberships->value, $imported->externalId, $holder === null ? 'The person who holds this membership is not placed.' : self::noPlan($imported, $noPlan), personId: $holder?->id, details: $holder === null
                ? self::line($planName, null, self::LINK_THE_PERSON_FIRST, null)
                : self::line(null, null, self::NAME_A_PLAN, null));
            $tally->membership($imported->externalId, $plan?->id, null, $imported->status, $imported->personReference);

            return true;
        }
        if ($household !== null) {
            if ($shared !== null) {
                $this->settle($tally, $plan, $imported, fn (): array => $this->update($pluginId, $imported, $shared, $pays), $pays ? $holder : null, $written, $holder, $placed, $shared);

                return true;
            }
            if (! $pays) {
                $payerPlaced = $this->links->isLinked($pluginId, ImportLinkType::Person, $this->households->getPayer($household)->id);
                $tally->unplaced(ImportType::Memberships->value, $imported->externalId, $payerPlaced
                    ? 'This membership\'s household has no membership on its plan from the record of the person who pays for the household.'
                    : 'The person who pays for this membership\'s household is not placed.', personId: $holder->id, details: $payerPlaced
                    ? self::line($planName, null, "Correct the household at {$sourceName}", ImportStepPlace::Source)
                    : self::line($planName, null, "Link the payer's record here first", null));
                $tally->membership($imported->externalId, $plan->id, null, $imported->status, $imported->personReference);

                return true;
            }
            $this->settle($tally, $plan, $imported, fn (): array => $this->open($pluginId, $imported, $holder, $plan, $household), $holder, $written, $holder, $placed, null);

            return true;
        }
        $named = $plan->isFamilyPlan() ? $tally->householdOf($holder->id) : null;
        if ($named !== null) {
            $tally->unplaced(ImportType::Memberships->value, $imported->externalId, "This membership's household at the source, {$named}, is not placed here, so no membership is opened for it until it is.", personId: $holder->id, details: self::line($planName, null, "Settle the household's line first", null));
            $tally->membership($imported->externalId, $plan->id, null, $imported->status, $imported->personReference);

            return true;
        }

        $candidates = $this->membershipPlans->whereOnPlanNow(Membership::query()->where('person_id', $holder->id), [$plan->id])->whereNull('household_id')->orderBy('id')->get()
            ->filter(fn (Membership $candidate): bool => ! $this->endedByImport($candidate) && ! $this->links->isLinked($pluginId, ImportLinkType::Membership, $candidate->id))->values();
        if ($candidates->count() > 1) {
            $tally->unplaced(ImportType::Memberships->value, $imported->externalId, 'This membership matches '.$candidates->count().' memberships here, and none is chosen for it.', personId: $holder->id, details: self::line($planName, null, 'End the memberships here that are not it', ImportStepPlace::Here));
            $tally->membership($imported->externalId, $plan->id, null, $imported->status, $imported->personReference);

            return true;
        }
        $matched = $candidates->first();
        if ($matched instanceof Membership) {
            $this->settle($tally, $plan, $imported, fn (): array => $this->update($pluginId, $imported, $matched, true), $holder, $written, $holder, $placed, $matched);

            return true;
        }
        $this->settle($tally, $plan, $imported, fn (): array => $this->open($pluginId, $imported, $holder, $plan, null), $holder, $written, $holder, $placed, null);

        return true;
    }

    /**
     * Place a record the source has switched off (MIG-2, MIG-3, MIG-25): it is no
     * membership in force, so it opens nothing and writes no span, and it is counted, never listed as not
     * placed. Where it is linked to a membership here that the source bills, and it is the record that
     * writes it, as a household's is only its payer's, that membership ends at once, as
     * {@see endNotInForce()} says, unless another record read in the run that leads to it is in force,
     * when nothing is ended and it is listed as a difference. One this system bills is left and listed.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportedMembership  $imported  The record, not in force.
     * @param  ?Plan  $plan  The plan here its plan maps to; null when none does.
     * @param  ImportTally  $tally  What the run has done.
     * @param  array<string, true>  $inForce  The source's ids of the records read in the run that are in force.
     */
    private function placeNotInForce(int $pluginId, ImportedMembership $imported, ?Plan $plan, ImportTally $tally, array $inForce): void
    {
        $tally->read(ImportType::Memberships, $imported->externalId);
        $tally->switchedOff($imported->externalId);
        $link = $this->links->find($pluginId, ImportLinkType::Membership, $imported->externalId);
        $membership = $link === null ? null : Membership::query()->whereKey($link->localId())->first();
        $personLink = $this->links->find($pluginId, ImportLinkType::Person, $imported->personReference);
        $holder = $personLink === null ? null : Person::query()->whereKey($personLink->localId())->first();
        $outcome = ImportOutcome::Unchanged;
        if ($membership !== null && $holder !== null && $this->writerOf($membership)?->id === $holder->id) {
            $outcome = $this->endNotInForce($pluginId, $imported, $membership, $holder, $tally, $inForce);
        }
        $tally->count($outcome);
        $tally->membership($imported->externalId, $plan?->id, $membership?->id, null, $imported->personReference, false);
    }

    /**
     * End a membership the source bills because the record that writes it is switched off: its last day
     * is the day before the run, or the record's last paid day where that is earlier; every span that
     * reads later is corrected down to that day, never below its own first day; its last day is set
     * through the writer, so it reads ended from the day after and never in grace; and every live link
     * that led to it ends as not in force, in the same transaction, so the record switched on again
     * is placed afresh as a new membership and this one stays ended. While the migration that allows that
     * end is pending the links stay live. Nothing is ended where another record read in the run that leads
     * to the membership is in force, nor where this system bills it; each is listed as a difference.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportedMembership  $imported  The record, not in force.
     * @param  Membership  $membership  The membership it is linked to and writes.
     * @param  Person  $holder  The person the record is of, placed here.
     * @param  ImportTally  $tally  What the run has done.
     * @param  array<string, true>  $inForce  The source's ids of the records read in the run that are in force.
     * @return ImportOutcome What came of the record.
     */
    private function endNotInForce(int $pluginId, ImportedMembership $imported, Membership $membership, Person $holder, ImportTally $tally, array $inForce): ImportOutcome
    {
        $links = $this->links->toMemberships($pluginId, [$membership->id]);
        if (array_filter($links, static fn (ImportLink $link): bool => isset($inForce[$link->source_reference])) !== []) {
            $tally->difference(ImportType::Memberships->value, $imported->externalId, 'The source has disabled this membership, but another of its records that leads to the same membership is in force, so the import ends nothing.', $holder->id, self::line(null, $membership->id, SessionImport::NOTHING_TO_DO, null));

            return ImportOutcome::Unchanged;
        }
        if (! $membership->isInChargeElsewhere()) {
            $tally->difference(ImportType::Memberships->value, $imported->externalId, 'The source has disabled this membership, but it is billed here, so the import leaves it.', $holder->id, self::line(null, $membership->id, self::END_IT_HERE, ImportStepPlace::Here));

            return ImportOutcome::Unchanged;
        }
        $yesterday = MembershipDetails::addDays($this->days->today(), -1);
        $endsOn = $imported->paidThrough !== null && $imported->paidThrough < $yesterday ? $imported->paidThrough : $yesterday;
        $outcome = $this->end($membership, $endsOn, $links, ImportLinkEnd::NotInForce, $tally, $imported->externalId, $holder->id);
        if ($outcome === ImportOutcome::Changed) {
            // The day it ended on is a field of its holder's account that a line's readers may not see (SEC-10, API-5).
            $tally->difference(ImportType::Memberships->value, $imported->externalId, 'The source has disabled this membership, so it was ended here.', $holder->id, self::line(null, $membership->id, SessionImport::NOTHING_TO_DO, null));
        }

        return $outcome;
    }

    /**
     * End a membership the source bills on a last day, in one transaction: every span that reads later is
     * corrected down to that day, never below its own first day; its last day is set through the writer, so
     * it reads ended from the day after and never in grace; and each live link given that led to it ends,
     * while the migration that allows that end is not pending. A refusal of the writer writes nothing and is
     * listed.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $endsOn  Its last day, `Y-m-d`, before today.
     * @param  list<ImportLink>  $links  The live links that led to it.
     * @param  ImportLinkEnd  $why  Why they end.
     * @param  ImportTally  $tally  What the run has done.
     * @param  string  $reference  The source's id the line of a refusal names.
     * @param  ?int  $holder  The row key of the person the line of a refusal names; null for none.
     * @return ImportOutcome Changed, unchanged where nothing was written, or refused.
     */
    private function end(Membership $membership, string $endsOn, array $links, ImportLinkEnd $why, ImportTally $tally, string $reference, ?int $holder): ImportOutcome
    {
        $before = $membership->ends_on;
        try {
            $written = $this->connections->connection()->transaction(function () use ($membership, $endsOn, $links, $why): bool {
                $any = false;
                foreach (MembershipPeriod::query()->where('membership_id', $membership->id)->orderBy('id')->get() as $period) {
                    $any = $this->shorten($period, $this->memberships->getPaidThrough($period), $endsOn) || $any;
                }
                $ended = $this->memberships->endFromImport($membership, $endsOn);
                if ($ended instanceof Refusal) {
                    throw new RecordRefused($ended);
                }
                if ($this->links->canEndAs($why)) {
                    foreach ($links as $link) {
                        $this->links->end($link, $why);
                        $any = true;
                    }
                }

                return $any;
            });
        } catch (RecordRefused $refused) {
            $tally->refused(ImportType::Memberships->value, $reference, $refused->refusal->message, $holder, self::line(null, $membership->id, self::CORRECT_IT_HERE, ImportStepPlace::Here));

            return ImportOutcome::Refused;
        }

        return ! $written && $before === $membership->ends_on ? ImportOutcome::Unchanged : ImportOutcome::Changed;
    }

    /**
     * Whether a membership is one the source bills that the import ended, because the source switched off
     * the record that wrote it: its last day has come and gone.
     *
     * @param  Membership  $membership  The membership.
     */
    private function endedByImport(Membership $membership): bool
    {
        return $membership->isInChargeElsewhere() && $membership->ends_on !== null && $membership->ends_on < $this->days->today();
    }

    /**
     * Why a record whose plan no plan here is mapped to is not placed: the reason its plan at the source
     * gives no plan, where that is known; else naming the source's plan, so an admin can see which of its
     * plans the map lacks.
     *
     * @param  ImportedMembership  $imported  The record.
     * @param  array<string, string>  $noPlan  Why each of the source's plans that maps to none gives none, by the source's id for it.
     */
    private static function noPlan(ImportedMembership $imported, array $noPlan): string
    {
        return $noPlan[$imported->planReference] ?? "No plan here is mapped to this membership's plan at the source, {$imported->planReference}.";
    }

    /**
     * What a line about a membership says beside its reason.
     *
     * @param  ?string  $planName  The name of the plan it is on, where a plan is in hand; null otherwise.
     * @param  ?int  $membershipId  The row key of the membership here; null for none.
     * @param  string  $step  What settles it.
     * @param  ?ImportStepPlace  $stepAt  Where.
     */
    private static function line(?string $planName, ?int $membershipId, string $step, ?ImportStepPlace $stepAt): LineDetails
    {
        return new LineDetails($planName, null, $membershipId === null ? null : PluginReferenceType::Membership, $membershipId, $step, $stepAt);
    }

    /**
     * The person whose record a membership's dates come from: the payer of the household it covers, who
     * is whoever pays for it now, so a change of payer at the source changes whose record is read (MIG-2);
     * else its holder.
     *
     * @param  Membership  $membership  The membership.
     */
    private function writerOf(Membership $membership): ?Person
    {
        $household = $membership->household_id === null ? null : Household::query()->whereKey($membership->household_id)->first();
        if ($household !== null) {
            return $this->households->getPayer($household);
        }

        return Person::query()->whereKey($membership->person_id)->first();
    }

    /**
     * The one membership on a plan that covers a household: one this system bills where there is one, so
     * the import is refused it, else the oldest an import source bills that the import has not ended.
     *
     * @param  Household  $household  The household.
     * @param  Plan  $plan  The plan.
     */
    private function householdMembership(Household $household, Plan $plan): ?Membership
    {
        $all = $this->membershipPlans->whereOnPlanNow(Membership::query()->where('household_id', $household->id), [$plan->id])->orderBy('id')->get()
            ->filter(fn (Membership $membership): bool => ! $this->endedByImport($membership))->values();

        return $all->first(static fn (Membership $membership): bool => ! $membership->isInChargeElsewhere()) ?? $all->first();
    }

    /**
     * Run one record's writes in a transaction of its own, and count what came of them: a refusal of the
     * writer is listed with its words and counted once.
     *
     * @param  ImportTally  $tally  What the run has done.
     * @param  Plan  $plan  The plan here the record maps to.
     * @param  ImportedMembership  $imported  The record.
     * @param  \Closure(): array{0: ImportOutcome, 1: int}  $writes  The writes, which answer what came of them and the membership.
     * @param  ?Person  $writer  The person whose record writes the membership; null for a record never written from.
     * @param  array<int, list<array{membershipId: int, startsOn: ?string, personReference: string}>>  $written  What each person's records write; added to.
     * @param  ?Person  $placedFor  The person the record is about, placed here, whether or not it writes the membership.
     * @param  array<int, list<array{membershipId: int, startsOn: ?string, personReference: string}>>  $placed  What each person's records were placed on, writers or not; added to.
     * @param  ?Membership  $membership  The membership the writes are made to, where it is on record already; null for one they open.
     */
    private function settle(ImportTally $tally, Plan $plan, ImportedMembership $imported, \Closure $writes, ?Person $writer, array &$written, ?Person $placedFor, array &$placed, ?Membership $membership): void
    {
        $membershipId = null;
        try {
            [$outcome, $membershipId] = $this->connections->connection()->transaction($writes);
        } catch (RecordRefused $refused) {
            $tally->refused(ImportType::Memberships->value, $imported->externalId, $refused->refusal->message, $placedFor?->id, self::line($plan->name, $membership?->id, self::CORRECT_IT_HERE, ImportStepPlace::Here));
            $tally->membership($imported->externalId, $plan->id, null, $imported->status, $imported->personReference);

            return;
        }
        $tally->count($outcome);
        $tally->membership($imported->externalId, $plan->id, $membershipId, $imported->status, $imported->personReference);
        if ($writer !== null && $outcome !== ImportOutcome::Refused) {
            $written[$writer->id][] = ['membershipId' => $membershipId, 'startsOn' => $imported->startsOn, 'personReference' => $imported->personReference];
        }
        if ($placedFor !== null) {
            $placed[$placedFor->id][] = ['membershipId' => $membershipId, 'startsOn' => $imported->startsOn, 'personReference' => $imported->personReference];
        }
    }

    /**
     * Open a membership the source bills, link it and record its span.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportedMembership  $imported  The record.
     * @param  Person  $holder  Who holds it, placed.
     * @param  Plan  $plan  Its plan here.
     * @param  ?Household  $household  The household it covers, which the holder pays for; null for none.
     * @return array{0: ImportOutcome, 1: int}
     *
     * @throws RecordRefused When the writer refuses it.
     */
    private function open(int $pluginId, ImportedMembership $imported, Person $holder, Plan $plan, ?Household $household): array
    {
        $opened = $this->memberships->create(new NewMembership($holder, $plan, household: $household, billedBy: MembershipBiller::ImportSource));
        if ($opened instanceof Refusal) {
            throw new RecordRefused($opened);
        }
        $this->links->linkMembership($pluginId, $imported->externalId, $opened->id, $imported->personReference);
        $this->recordSpan($opened, $imported);

        return [ImportOutcome::Made, $opened->id];
    }

    /**
     * Link a record to a membership on record, or move its link there, and bring the membership up to
     * date from it where the record writes it: this system's own is left as it is and counted refused
     * (MIG-25).
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportedMembership  $imported  The record.
     * @param  Membership  $membership  The membership here.
     * @param  bool  $writes  Whether the record writes the membership's dates.
     * @return array{0: ImportOutcome, 1: int}
     *
     * @throws RecordRefused When the writer refuses a span.
     */
    private function update(int $pluginId, ImportedMembership $imported, Membership $membership, bool $writes): array
    {
        $before = $this->links->find($pluginId, ImportLinkType::Membership, $imported->externalId)?->membership_id;
        $this->links->linkMembership($pluginId, $imported->externalId, $membership->id, $imported->personReference);
        $linked = $before !== $membership->id;
        if (! $writes) {
            return [$linked ? ImportOutcome::Changed : ImportOutcome::Unchanged, $membership->id];
        }
        if (! $membership->isInChargeElsewhere()) {
            return [ImportOutcome::Refused, $membership->id];
        }

        return [$this->recordSpan($membership, $imported) || $linked ? ImportOutcome::Changed : ImportOutcome::Unchanged, $membership->id];
    }

    /**
     * Bring the source's paid span here, and say whether anything was written. A span is never changed
     * once recorded, and each is read by its latest correction. Where the import has recorded no span with
     * the source's first day, or the latest of those reads earlier than the source's last paid day, or the
     * source gives no end and they have one, a span is recorded as for a new one. Then, where the source's
     * last paid day is earlier than a span the import recorded reads, whatever that span's first day, the
     * span is corrected to it, and never below its own first day, so standing follows the source down as
     * well as up (MIG-3, MIG-25, MEM-6).
     *
     * @param  Membership  $membership  The membership, which the source bills.
     * @param  ImportedMembership  $imported  What the source gives.
     *
     * @throws RecordRefused When the writer refuses it.
     */
    private function recordSpan(Membership $membership, ImportedMembership $imported): bool
    {
        if ($imported->startsOn === null) {
            return $imported->paidThrough !== null && $this->recordSeenSpan($membership, $imported->paidThrough);
        }
        [$recorded, $ends] = $this->standingSpans($membership);
        $sameStart = [];
        foreach ($recorded as $period) {
            if ($period->starts_on === $imported->startsOn) {
                $sameStart[] = $ends[$period->id];
            }
        }
        $latest = self::latestOf($sameStart);
        $later = $imported->paidThrough === null ? $latest !== null : $latest !== null && $imported->paidThrough > $latest;
        $written = false;
        if ($sameStart === [] || $later) {
            $period = $this->memberships->recordPeriod($membership, $imported->startsOn, $imported->paidThrough, MembershipWriter::Import);
            if ($period instanceof Refusal) {
                throw new RecordRefused($period);
            }
            $written = true;
        }
        if ($imported->paidThrough !== null) {
            foreach ($recorded as $period) {
                $written = $this->shorten($period, $ends[$period->id], $imported->paidThrough) || $written;
            }
        }

        return $written;
    }

    /**
     * Bring a last paid day that a source gives with no first day of its span, as what the import itself
     * saw, and say whether anything was written (MIG-2). The first span
     * begins on the day of the run that first brings it, and ends on the last paid day; where that day has
     * passed already, the span is that one day, so standing is derived from it and is never claimed good.
     * A last paid day moved later begins a span on the day after the latest one recorded ends, or on the
     * day of the run where that is later, and never after its own last day; one moved earlier corrects
     * every span that reads later, as {@see recordSpan()} does. So no paid day before the first run that
     * brought the membership is claimed, no lapse is filled in, and no span is without an end.
     *
     * @param  Membership  $membership  The membership, which the source bills.
     * @param  string  $paidThrough  The last paid day the source gives, `Y-m-d`.
     *
     * @throws RecordRefused When the writer refuses it.
     */
    private function recordSeenSpan(Membership $membership, string $paidThrough): bool
    {
        [$recorded, $ends] = $this->standingSpans($membership);
        $latest = self::latestOf(array_values($ends));
        $seenFrom = min($this->days->today(), $paidThrough);
        $startsOn = null;
        if ($recorded === []) {
            $startsOn = $seenFrom;
        } elseif ($latest !== null && $paidThrough > $latest) {
            $startsOn = max(MembershipDetails::addDays($latest, 1), $seenFrom);
        }
        $written = false;
        if ($startsOn !== null) {
            $period = $this->memberships->recordPeriod($membership, $startsOn, $paidThrough, MembershipWriter::Import);
            if ($period instanceof Refusal) {
                throw new RecordRefused($period);
            }
            $written = true;
        }
        foreach ($recorded as $period) {
            $written = $this->shorten($period, $ends[$period->id], $paidThrough) || $written;
        }

        return $written;
    }

    /**
     * The spans the import itself recorded of a membership that stand, in row order, and the day each ends
     * as read now: a withdrawn one is passed by as if it were not recorded.
     *
     * @param  Membership  $membership  The membership.
     * @return array{0: list<MembershipPeriod>, 1: array<int, ?string>} The spans, and each one's day by its row key.
     */
    private function standingSpans(Membership $membership): array
    {
        $recorded = array_values(MembershipPeriod::query()->where('membership_id', $membership->id)->where('recorded_by', PeriodSource::Import->value)->orderBy('id')->get()->all());
        $ends = $this->memberships->getPaidThroughByPeriod($recorded);
        $standing = array_values(array_filter($recorded, static fn (MembershipPeriod $period): bool => ! PeriodCorrections::isWithdrawn($period->starts_on, $ends[$period->id])));

        return [$standing, array_intersect_key($ends, array_flip(array_map(static fn (MembershipPeriod $period): int => $period->id, $standing)))];
    }

    /**
     * Correct a span that reads later than a day to that day, never below its own first day, and say
     * whether a correction was written.
     *
     * @param  MembershipPeriod  $period  The span.
     * @param  ?string  $end  The day it reads now, `Y-m-d`; null for no end.
     * @param  string  $day  The latest day it may read, `Y-m-d`.
     *
     * @throws RecordRefused When the writer refuses it.
     */
    private function shorten(MembershipPeriod $period, ?string $end, string $day): bool
    {
        $target = max($day, $period->starts_on);
        if ($end !== null && $target >= $end) {
            return false;
        }
        $correction = $this->memberships->correctPeriod($period, $target, MembershipWriter::Import);
        if ($correction instanceof Refusal) {
            throw new RecordRefused($correction);
        }

        return true;
    }

    /**
     * End the memberships the people of this run moved away from at the source (MIG-2): for each
     * person whose records were placed, payer or not, each membership of one person they hold, and for
     * one whose records write a household's membership each other membership of a household they pay
     * for, that the source bills, that a live link of this source leads to from a record of the same
     * person at the source as a record placed now, and that no record read in this run leads to; one that
     * only another of the person's records led to, as with a person merged from two records one of which
     * is gone, is the whole run's to end as gone (MIG-3). Each such membership ends as a correction of each span that reads later, never
     * below the span's own first day: on the day before the earliest first day of their records placed
     * now where that day comes after the old membership began, as with a source that gives each level its
     * own first day; else on the day before the run, since a source that keeps one member-since day across
     * a change of level, or gives no first day at all, says nothing of when the level changed. Every live link that led to it ends, as
     * moved to another plan, in the transaction that corrects its spans, so later runs neither end it
     * as gone nor list it again; while the migration that allows that end is pending the links
     * stay live. The difference says only that it was ended, since the day a membership is paid through
     * is a field of its holder's account that a line's readers may not see (SEC-10, API-5). One this
     * system bills is left and listed.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  array<int, list<array{membershipId: int, startsOn: ?string, personReference: string}>>  $written  What each person's records write now, by the person's row key.
     * @param  array<int, list<array{membershipId: int, startsOn: ?string, personReference: string}>>  $placed  What each person's records were placed on now, writers or not, by the person's row key.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function endMoved(int $pluginId, array $written, array $placed, ImportTally $tally): void
    {
        $read = array_fill_keys($tally->readOf(ImportType::Memberships), true);
        $yesterday = MembershipDetails::addDays($this->days->today(), -1);
        foreach (array_keys($placed + $written) as $personId) {
            $records = [...($placed[$personId] ?? []), ...($written[$personId] ?? [])];
            $now = array_map(static fn (array $one): int => $one['membershipId'], $records);
            $days = array_values(array_filter(array_map(static fn (array $one): ?string => $one['startsOn'], $records), static fn (?string $day): bool => $day !== null));
            // A record that gives no first day says nothing of when the move came, so the old membership ends on the day before the run (MIG-2).
            $newStart = $days === [] ? null : min($days);
            $references = array_fill_keys(array_map(static fn (array $one): string => $one['personReference'], $records), true);
            $paid = isset($written[$personId]) ? Household::query()->where('payer_person_id', $personId)->pluck('id')->all() : [];
            $theirs = Membership::query()->whereNotIn('id', $now)->where(static function (Builder $query) use ($personId, $paid): void {
                $query->where(static fn (Builder $own): Builder => $own->where('person_id', $personId)->whereNull('household_id'));
                if ($paid !== []) {
                    $query->orWhereIn('household_id', $paid);
                }
            })->orderBy('id')->get();
            foreach ($theirs as $old) {
                $links = $this->links->toMemberships($pluginId, [$old->id]);
                if ($links === [] || array_filter($links, static fn (ImportLink $link): bool => isset($read[$link->source_reference])) !== []) {
                    continue;
                }
                if (array_filter($links, fn (ImportLink $link): bool => isset($references[$this->links->personReferenceOf($link) ?? ''])) === []) {
                    // No record of this person at the source leads to it, as when a merged person's other record is gone: a whole run ends it as gone (MIG-3).
                    continue;
                }
                $reference = $links[0]->source_reference;
                if (! $old->isInChargeElsewhere()) {
                    $tally->difference(ImportType::Memberships->value, $reference, 'This membership\'s holder moved to another plan at the source, but it is billed here, so the import leaves it.', $personId, self::line(null, $old->id, self::END_IT_HERE, ImportStepPlace::Here));

                    continue;
                }
                $periods = MembershipPeriod::query()->where('membership_id', $old->id)->orderBy('id')->get();
                $began = $periods->min('starts_on');
                $endsOn = $newStart !== null && is_string($began) && $newStart > $began ? MembershipDetails::addDays($newStart, -1) : $yesterday;
                try {
                    $ended = $this->connections->connection()->transaction(function () use ($periods, $endsOn, $links): bool {
                        $any = false;
                        foreach ($periods as $period) {
                            $any = $this->shorten($period, $this->memberships->getPaidThrough($period), $endsOn) || $any;
                        }
                        if ($this->links->canEndForMove()) {
                            foreach ($links as $link) {
                                $this->links->end($link, ImportLinkEnd::MovedPlan);
                            }
                            $any = true;
                        }

                        return $any;
                    });
                } catch (RecordRefused $refused) {
                    $tally->refused(ImportType::Memberships->value, $reference, $refused->refusal->message, $personId, self::line(null, $old->id, self::CORRECT_IT_HERE, ImportStepPlace::Here));

                    continue;
                }
                $tally->ended($old->id);
                if ($ended) {
                    $tally->difference(ImportType::Memberships->value, $reference, 'This membership\'s holder moved to another plan at the source, so it was ended here.', $personId, self::line(null, $old->id, SessionImport::NOTHING_TO_DO, null));
                }
            }
        }
    }

    /**
     * The latest of some last paid days, where null is no end and so the latest of all.
     *
     * @param  list<?string>  $ends  The days, `Y-m-d`, or null.
     */
    private static function latestOf(array $ends): ?string
    {
        if ($ends === [] || in_array(null, $ends, true)) {
            return null;
        }

        return max($ends);
    }
}
