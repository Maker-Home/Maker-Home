<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Memberships\Memberships;
use App\Contracts\People\Households;
use App\Contracts\SettingsReader;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Integrations\ImportType;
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
use App\Services\Memberships\PlanService;
use App\Support\Imports\ImportedMembership;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\ImportTally;
use App\Support\Imports\RecordRefused;
use App\Support\Memberships\MembershipFacts;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Places a source's memberships (docs/design.md MIG-2, MIG-3, MIG-14, MIG-25, R87, R207, R208), writing
 * only through the memberships part's writer, as the import, each record in a transaction of its own.
 *
 * A membership is found by its link first. A link to a membership that covers a household its person is
 * no longer in is a record placed afresh, by the household they are in now, and the link is moved to
 * what it is placed on. With no link, its person must be placed already and its plan must be one the plan
 * map names (plans are entered by hand, D175); otherwise it is listed as not placed, with the source's id
 * for a plan no plan here is mapped to.
 *
 * A source gives a membership for each person who holds a plan there, so on a plan here that covers a
 * household each member of the household brings a record of it (R87). The household's one membership is
 * found first, for every member's record, its payer's included: each record is linked to it, and its
 * spans are brought from the record of the person who pays for the household, whoever pays for it now.
 * The record of each other person in it is counted in the comparison and never written from. One is
 * opened, covering the household, only when it has none, and only from its payer's record, so the
 * payers' records are placed first and a member's record whose household has none yet is listed as not
 * placed, saying why. A record on such a plan whose person the source puts in a household that is not
 * placed here opens nothing, and is listed as not placed until the household exists.
 *
 * A membership this system bills is this system's to write (MIG-25): the import leaves it and counts the
 * record refused, and the writer's own guard refuses the import the same way. A write the writer refuses
 * for any other reason is listed with the refusal's words. Its paid span is brought as {@see recordSpan()}
 * says: a span is never changed, so a last paid day the source moves earlier is recorded as a correction
 * of every span that reads later, and one it moves later as a span of its own.
 *
 * A source keys a person's membership by its own id for it, or by the person and the plan together, so a
 * person who moves to another plan at the source brings a new record (R208). Once the run has placed it,
 * the membership the person's old record was linked to, which no record read in the run leads to, ends,
 * as {@see endMoved()} says, whether the new record is their own or a household's they joined, and the
 * links that led to it end with it. It is listed as a difference, once. A person whose record is simply
 * gone from the source ends nothing (rule 8 of the gap rulings). A record linked to a membership whose
 * person's record leads to nobody here writes nothing and is listed; one linked to one person's
 * membership that another person holds, as after its person's link was undone and made again to the
 * right person, is placed afresh for its person (R253).
 *
 * Only a record the source counts as in force is a membership (the ruling on who is a member). One it
 * has switched off opens nothing and writes no span, and is counted, never listed as not placed; one
 * linked to a membership here that it writes is ended at once, as {@see placeNotInForce()} says, and
 * switched on again it is placed afresh as a new membership. A record that gives its last paid day and
 * no first day of that span is brought as what the import itself saw ({@see recordSeenSpan()}). What the
 * source says of every record, placed or not, is kept beside it ({@see ImportedMembershipRecords}), and
 * nothing here reads the first day joined or whether it renews automatically.
 */
final readonly class MembershipImport
{
    /**
     * @param  ConnectionResolverInterface  $connections  Each record's transaction. Its default connection is asked at each call.
     * @param  Memberships  $memberships  Opens memberships and records their spans.
     * @param  Households  $households  The household a family plan covers.
     * @param  PlanService  $plans  The plans the map names.
     * @param  SettingsReader  $settings  The plan map.
     * @param  ImportLinks  $links  The links.
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @param  ImportedMembershipRecords  $records  What the source says of each record, kept.
     * @param  MembershipPlans  $membershipPlans  The plan each membership is on today.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Memberships $memberships,
        private Households $households,
        private PlanService $plans,
        private SettingsReader $settings,
        private ImportLinks $links,
        private MembershipDays $days,
        private ImportedMembershipRecords $records,
        private MembershipPlans $membershipPlans,
    ) {}

    /**
     * The plans here a source's plans map to, by the source's id for each: those the map names and that
     * exist.
     *
     * @param  string  $sourceName  The source's name, which the map is kept under.
     * @return array<string, Plan>
     */
    public function planMap(string $sourceName): array
    {
        $map = $this->settings->structured(ImportSettings::PLAN_MAP)[$sourceName] ?? [];
        $plans = [];
        if (is_array($map)) {
            foreach ($map as $reference => $planId) {
                $plan = is_string($planId) ? $this->plans->find($planId) : null;
                if ($plan !== null) {
                    $plans[(string) $reference] = $plan;
                }
            }
        }

        return $plans;
    }

    /**
     * Place every record of memberships a run read: those of a household's members after the rest, so a
     * household's membership is placed from its payer's record before its members' are linked to it;
     * then end what the people who moved to another plan held on the old one.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<ImportedRecord>  $records  The records, in the source's order.
     * @param  array<string, Plan>  $planMap  The source's plans mapped to plans here.
     * @param  ImportTally  $tally  What the run has done.
     */
    public function placeAll(int $pluginId, array $records, array $planMap, ImportTally $tally): void
    {
        $inForce = [];
        foreach ($records as $record) {
            $imported = ImportedMembership::from($record);
            if (is_string($imported)) {
                continue;
            }
            $this->records->keep($pluginId, $imported);
            if ($imported->inForce) {
                $inForce[$imported->outsideId] = true;
            }
        }
        $written = [];
        $placed = [];
        $members = [];
        foreach ($records as $record) {
            if (! $this->place($pluginId, $record, $planMap, $tally, false, $written, $placed, $inForce)) {
                $members[] = $record;
            }
        }
        foreach ($members as $record) {
            $this->place($pluginId, $record, $planMap, $tally, true, $written, $placed, $inForce);
        }
        $this->endMoved($pluginId, $written, $placed, $tally);
    }

    /**
     * Place one record of memberships.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportedRecord  $record  The record.
     * @param  array<string, Plan>  $planMap  The source's plans mapped to plans here.
     * @param  ImportTally  $tally  What the run has done.
     * @param  bool  $payersPlaced  Whether every payer's record has been placed already.
     * @param  array<int, list<array{membershipId: int, startsOn: ?string, personReference: string}>>  $written  The memberships each person's records were placed on and write, with the source's id of the person's record, by the person's row key; added to.
     * @param  array<int, list<array{membershipId: int, startsOn: ?string, personReference: string}>>  $placed  The memberships each person's records were placed on, writers or not, likewise; added to.
     * @param  array<string, true>  $inForce  The source's ids of the records read in the run that are in force.
     * @return bool Whether it was placed or listed; false for a household member's record that waits
     *              until the payers' records are placed, of which nothing is written or counted yet.
     */
    private function place(int $pluginId, ImportedRecord $record, array $planMap, ImportTally $tally, bool $payersPlaced, array &$written, array &$placed, array $inForce): bool
    {
        $imported = ImportedMembership::from($record);
        if (is_string($imported)) {
            $tally->read(ImportType::Memberships, $record->outsideId);
            $tally->unplaced(ImportType::Memberships->value, $record->outsideId, $imported);

            return true;
        }
        $plan = $planMap[$imported->planReference] ?? null;
        if (! $imported->inForce) {
            $this->placeNotInForce($pluginId, $imported, $plan, $tally, $inForce);

            return true;
        }
        if ($imported->startsOn !== null && ! $imported->paidThroughGiven) {
            // A record that does not carry its last paid day says nothing of it, which is never read as paid with no end.
            $tally->read(ImportType::Memberships, $record->outsideId);
            $tally->unplaced(ImportType::Memberships->value, $imported->outsideId, 'It does not carry its last paid day, so nothing of it is written. Look at whether the field map names that field.');
            $tally->membership($imported->outsideId, $plan?->id, $this->links->find($pluginId, ImportLinkType::Membership, $imported->outsideId)?->membership_id, $imported->standing, $imported->personReference);

            return true;
        }
        $link = $this->links->find($pluginId, ImportLinkType::Membership, $imported->outsideId);
        $membership = $link === null ? null : Membership::query()->whereKey($link->localId())->first();
        $personLink = $this->links->find($pluginId, ImportLinkType::Person, $imported->personReference);
        $holder = $personLink === null ? null : Person::query()->whereKey($personLink->localId())->first();
        if ($membership !== null && $holder !== null && $membership->household_id !== null && $this->households->of($holder)?->id !== $membership->household_id) {
            // Linked to the membership of a household its person has left: placed afresh, and the link moved (R207).
            $membership = null;
        }
        if ($membership !== null && $holder !== null && $membership->household_id === null && $membership->person_id !== $holder->id) {
            // Linked to one person's membership that someone else holds, as after its person's link was undone and made again: placed afresh, and the link moved (R253).
            $membership = null;
        }
        if ($membership !== null && $this->endedByImport($membership)) {
            // Linked to a membership the import ended when the source switched the record off, as while the migration that ends its link is pending: switched on again, it is placed afresh.
            $membership = null;
        }
        $household = $membership === null && $holder !== null && $plan !== null && $plan->isFamilyPlan() ? $this->households->of($holder) : null;
        $pays = $household !== null && $this->households->payer($household)->id === $holder->id;
        $shared = $household === null ? null : $this->householdMembership($household, $plan);
        if ($household !== null && ! $pays && $shared === null && ! $payersPlaced) {
            return false;
        }
        $tally->read(ImportType::Memberships, $record->outsideId);
        if ($membership !== null && $holder === null) {
            // Its person's record leads to nobody here, as when its link was undone: nothing is written from it.
            $tally->unplaced(ImportType::Memberships->value, $imported->outsideId, 'The person who holds it is not placed.');
            $tally->membership($imported->outsideId, $plan?->id, $membership->id, $imported->standing, $imported->personReference);

            return true;
        }
        if ($membership !== null) {
            if ($plan === null || $this->membershipPlans->now($membership)->id !== $plan->id) {
                $tally->unplaced(ImportType::Memberships->value, $imported->outsideId, $plan === null ? self::noPlan($imported) : 'Its plan at the source is not the plan of the membership it is linked to.');
                $tally->membership($imported->outsideId, $plan?->id, $membership->id, $imported->standing, $imported->personReference);

                return true;
            }
            if ($this->writerOf($membership)?->id !== $holder->id) {
                // The record of someone the membership covers who does not pay for it: never written from.
                $tally->count(ImportOutcome::Unchanged);
                $tally->membership($imported->outsideId, $plan->id, $membership->id, $imported->standing, $imported->personReference);
                $placed[$holder->id][] = ['membershipId' => $membership->id, 'startsOn' => $imported->startsOn, 'personReference' => $imported->personReference];

                return true;
            }
            $this->settle($tally, $plan, $imported, fn (): array => $this->update($pluginId, $imported, $membership, true), $holder, $written, $holder, $placed);

            return true;
        }
        if ($holder === null || $plan === null) {
            $tally->unplaced(ImportType::Memberships->value, $imported->outsideId, $holder === null ? 'The person who holds it is not placed.' : self::noPlan($imported));
            $tally->membership($imported->outsideId, $plan?->id, null, $imported->standing, $imported->personReference);

            return true;
        }
        if ($household !== null) {
            if ($shared !== null) {
                $this->settle($tally, $plan, $imported, fn (): array => $this->update($pluginId, $imported, $shared, $pays), $pays ? $holder : null, $written, $holder, $placed);

                return true;
            }
            if (! $pays) {
                $payerPlaced = $this->links->isLinked($pluginId, ImportLinkType::Person, $this->households->payer($household)->id);
                $tally->unplaced(ImportType::Memberships->value, $imported->outsideId, $payerPlaced
                    ? 'Its household has no membership on this plan from the record of the person who pays for it.'
                    : 'The person who pays for its household is not placed.');
                $tally->membership($imported->outsideId, $plan->id, null, $imported->standing, $imported->personReference);

                return true;
            }
            $this->settle($tally, $plan, $imported, fn (): array => $this->open($pluginId, $imported, $holder, $plan, $household), $holder, $written, $holder, $placed);

            return true;
        }
        $named = $plan->isFamilyPlan() ? $tally->householdOf($holder->id) : null;
        if ($named !== null) {
            $tally->unplaced(ImportType::Memberships->value, $imported->outsideId, "Its household at the source, {$named}, is not placed here, so no membership is opened for it until it is.");
            $tally->membership($imported->outsideId, $plan->id, null, $imported->standing, $imported->personReference);

            return true;
        }

        $candidates = $this->membershipPlans->whereOnPlanNow(Membership::query()->where('person_id', $holder->id), [$plan->id])->whereNull('household_id')->orderBy('id')->get()
            ->filter(fn (Membership $candidate): bool => ! $this->endedByImport($candidate) && ! $this->links->isLinked($pluginId, ImportLinkType::Membership, $candidate->id))->values();
        if ($candidates->count() > 1) {
            $tally->unplaced(ImportType::Memberships->value, $imported->outsideId, $candidates->count().' memberships on record match it, and none is chosen for it.');
            $tally->membership($imported->outsideId, $plan->id, null, $imported->standing, $imported->personReference);

            return true;
        }
        $matched = $candidates->first();
        if ($matched instanceof Membership) {
            $this->settle($tally, $plan, $imported, fn (): array => $this->update($pluginId, $imported, $matched, true), $holder, $written, $holder, $placed);

            return true;
        }
        $this->settle($tally, $plan, $imported, fn (): array => $this->open($pluginId, $imported, $holder, $plan, null), $holder, $written, $holder, $placed);

        return true;
    }

    /**
     * Place a record the source has switched off (the ruling on who is a member, MIG-3, MIG-25): it is no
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
        $tally->read(ImportType::Memberships, $imported->outsideId);
        $tally->switchedOff($imported->outsideId);
        $link = $this->links->find($pluginId, ImportLinkType::Membership, $imported->outsideId);
        $membership = $link === null ? null : Membership::query()->whereKey($link->localId())->first();
        $personLink = $this->links->find($pluginId, ImportLinkType::Person, $imported->personReference);
        $holder = $personLink === null ? null : Person::query()->whereKey($personLink->localId())->first();
        $outcome = ImportOutcome::Unchanged;
        if ($membership !== null && $holder !== null && $this->writerOf($membership)?->id === $holder->id) {
            $outcome = $this->endNotInForce($pluginId, $imported, $membership, $holder, $tally, $inForce);
        }
        $tally->count($outcome);
        $tally->membership($imported->outsideId, $plan?->id, $membership?->id, null, $imported->personReference, false);
    }

    /**
     * End a membership the source bills because the record that writes it is switched off: its last day
     * is the day before the run, or the record's last paid day where that is earlier; every span that
     * reads later is corrected down to that day, never below its own first day; its last day is set
     * through the writer, so it reads ended from the day after and never in grace; and every live link
     * that led to it ends as no longer in force, in the same transaction, so the record switched on again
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
            $tally->difference(ImportType::Memberships->value, $imported->outsideId, 'The source has disabled it, but another of its records that leads to the same membership is in force, so the import ends nothing.', $holder->id);

            return ImportOutcome::Unchanged;
        }
        if (! $membership->isInChargeElsewhere()) {
            $tally->difference(ImportType::Memberships->value, $imported->outsideId, 'The source has disabled it, but this system bills it, so the import leaves it.', $holder->id);

            return ImportOutcome::Unchanged;
        }
        $yesterday = MembershipFacts::addDays($this->days->today(), -1);
        $endsOn = $imported->paidThrough !== null && $imported->paidThrough < $yesterday ? $imported->paidThrough : $yesterday;
        $before = $membership->ends_on;
        try {
            $written = $this->connections->connection()->transaction(function () use ($membership, $endsOn, $links): bool {
                $any = false;
                foreach (MembershipPeriod::query()->where('membership_id', $membership->id)->orderBy('id')->get() as $period) {
                    $any = $this->shorten($period, $this->memberships->paidThrough($period), $endsOn) || $any;
                }
                $ended = $this->memberships->endFromImport($membership, $endsOn);
                if ($ended instanceof Refusal) {
                    throw new RecordRefused($ended);
                }
                if ($this->links->canEndNotInForce()) {
                    foreach ($links as $link) {
                        $this->links->end($link, ImportLinkEnd::NotInForce);
                        $any = true;
                    }
                }

                return $any;
            });
        } catch (RecordRefused $refused) {
            $tally->refused(ImportType::Memberships->value, $imported->outsideId, $refused->refusal->message);

            return ImportOutcome::Refused;
        }
        if (! $written && $before === $membership->ends_on) {
            return ImportOutcome::Unchanged;
        }
        // The day it ended on is a field of its holder's account that a line's readers may not see (SEC-10, API-5).
        $tally->difference(ImportType::Memberships->value, $imported->outsideId, 'The source has disabled it, so it was ended.', $holder->id);

        return ImportOutcome::Changed;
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
     * Why a record whose plan no plan here is mapped to is not placed, naming the source's plan, so an
     * admin can see which of its plans the map lacks.
     *
     * @param  ImportedMembership  $imported  The record.
     */
    private static function noPlan(ImportedMembership $imported): string
    {
        return "No plan here is mapped to its plan at the source, {$imported->planReference}.";
    }

    /**
     * The person whose record a membership's dates come from: the payer of the household it covers, who
     * is whoever pays for it now, so a change of payer at the source changes whose record is read (R87);
     * else its holder.
     *
     * @param  Membership  $membership  The membership.
     */
    private function writerOf(Membership $membership): ?Person
    {
        $household = $membership->household_id === null ? null : Household::query()->whereKey($membership->household_id)->first();
        if ($household !== null) {
            return $this->households->payer($household);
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
     */
    private function settle(ImportTally $tally, Plan $plan, ImportedMembership $imported, \Closure $writes, ?Person $writer, array &$written, ?Person $placedFor, array &$placed): void
    {
        $membershipId = null;
        try {
            [$outcome, $membershipId] = $this->connections->connection()->transaction($writes);
        } catch (RecordRefused $refused) {
            $tally->refused(ImportType::Memberships->value, $imported->outsideId, $refused->refusal->message);
            $tally->membership($imported->outsideId, $plan->id, null, $imported->standing, $imported->personReference);

            return;
        }
        $tally->count($outcome);
        $tally->membership($imported->outsideId, $plan->id, $membershipId, $imported->standing, $imported->personReference);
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
        $opened = $this->memberships->open(new NewMembership($holder, $plan, household: $household, billedBy: MembershipBiller::ImportSource));
        if ($opened instanceof Refusal) {
            throw new RecordRefused($opened);
        }
        $this->links->linkMembership($pluginId, $imported->outsideId, $opened->id, $imported->personReference);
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
        $before = $this->links->find($pluginId, ImportLinkType::Membership, $imported->outsideId)?->membership_id;
        $this->links->linkMembership($pluginId, $imported->outsideId, $membership->id, $imported->personReference);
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
        $recorded = MembershipPeriod::query()->where('membership_id', $membership->id)->where('recorded_by', PeriodSource::Import->value)->orderBy('id')->get();
        $ends = [];
        $sameStart = [];
        foreach ($recorded as $period) {
            $ends[$period->id] = $this->memberships->paidThrough($period);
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
     * saw, and say whether anything was written (the ruling on a membership's history). The first span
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
        $recorded = MembershipPeriod::query()->where('membership_id', $membership->id)->where('recorded_by', PeriodSource::Import->value)->orderBy('id')->get();
        $ends = [];
        foreach ($recorded as $period) {
            $ends[$period->id] = $this->memberships->paidThrough($period);
        }
        $latest = self::latestOf(array_values($ends));
        $seenFrom = min($this->days->today(), $paidThrough);
        $startsOn = null;
        if ($recorded->isEmpty()) {
            $startsOn = $seenFrom;
        } elseif ($latest !== null && $paidThrough > $latest) {
            $startsOn = max(MembershipFacts::addDays($latest, 1), $seenFrom);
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
     * End the memberships the people of this run moved away from at the source (R208, R87): for each
     * person whose records were placed, payer or not, each membership of one person they hold, and for
     * one whose records write a household's membership each other membership of a household they pay
     * for, that the source bills, that a live link of this source leads to from a record of the same
     * person at the source as a record placed now, and that no record read in this run leads to; one that
     * only another of the person's records led to, as with a person merged from two records one of which
     * is gone, is listed as gone and never ended (R117). Each such membership ends as a correction of each span that reads later, never
     * below the span's own first day: on the day before the earliest first day of their records placed
     * now where that day comes after the old membership began, as with a source that gives each level its
     * own first day; else on the day before the run, since a source that keeps one member-since day across
     * a change of level, or gives no first day at all, says nothing of when the level changed. Every live link that led to it ends, as
     * moved to another plan, in the transaction that corrects its spans, so later runs neither count it
     * as no longer given nor list it again; while the migration that allows that end is pending the links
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
        $yesterday = MembershipFacts::addDays($this->days->today(), -1);
        foreach (array_keys($placed + $written) as $personId) {
            $records = [...($placed[$personId] ?? []), ...($written[$personId] ?? [])];
            $now = array_map(static fn (array $one): int => $one['membershipId'], $records);
            $days = array_values(array_filter(array_map(static fn (array $one): ?string => $one['startsOn'], $records), static fn (?string $day): bool => $day !== null));
            // A record that gives no first day says nothing of when the move came, so the old membership ends on the day before the run (R208).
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
                    // No record of this person at the source leads to it, as when a merged person's other record is gone: listed as gone, never ended (R117).
                    continue;
                }
                $reference = $links[0]->source_reference;
                if (! $old->isInChargeElsewhere()) {
                    $tally->difference(ImportType::Memberships->value, $reference, 'Its holder moved to another plan at the source, but this system bills it, so the import leaves it.', $personId);

                    continue;
                }
                $periods = MembershipPeriod::query()->where('membership_id', $old->id)->orderBy('id')->get();
                $began = $periods->min('starts_on');
                $endsOn = $newStart !== null && is_string($began) && $newStart > $began ? MembershipFacts::addDays($newStart, -1) : $yesterday;
                try {
                    $ended = $this->connections->connection()->transaction(function () use ($periods, $endsOn, $links): bool {
                        $any = false;
                        foreach ($periods as $period) {
                            $any = $this->shorten($period, $this->memberships->paidThrough($period), $endsOn) || $any;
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
                    $tally->refused(ImportType::Memberships->value, $reference, $refused->refusal->message);

                    continue;
                }
                $tally->ended($old->id);
                if ($ended) {
                    $tally->difference(ImportType::Memberships->value, $reference, 'Its holder moved to another plan at the source, so it was ended.', $personId);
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
