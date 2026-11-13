<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Memberships\Memberships;
use App\Contracts\People\Households;
use App\Contracts\SettingsReader;
use App\Enums\Imports\ImportLinkKind;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Integrations\ImportKind;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Memberships\PlanService;
use App\Support\Imports\ImportedMembership;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\ImportTally;
use App\Support\Imports\RecordRefused;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * Places a source's memberships (docs/design.md MIG-2, MIG-3, MIG-14, MIG-25), writing only through the
 * memberships part's writer, as the import, each record in a transaction of its own.
 *
 * A membership is found by its link first. With no link, its person must be placed already and its plan
 * must be one the plan map names (plans are entered by hand, D175); otherwise it is listed as not placed.
 * It is then matched among that person's memberships on that plan: one is linked, two or more are listed
 * as not placed, and with none a membership is opened that the source bills, covering the person's
 * household on a family plan. Its paid span is recorded unless one with the same days is already.
 *
 * A source gives a membership for each person who holds a plan there, so on a plan here that covers a
 * household each member of the household brings a record of it (R87). The household's one membership is
 * opened from, and its spans brought from, the record of the person who pays for the household; the
 * record of each other person in it is linked to that membership, counted in the comparison, and never
 * written from. So the payers' records are placed first, and a member's record whose household has no
 * membership the source bills on that plan is listed as not placed, saying why. A
 * membership this system bills is this system's to write (MIG-25): the import leaves it and counts the
 * record refused, and the writer's own guard refuses the import the same way. A membership whose plan
 * the source has changed is listed as not placed, since nothing here moves a membership to another plan.
 */
final readonly class MembershipImport
{
    /**
     * @param  ConnectionInterface  $database  Each record's transaction.
     * @param  Memberships  $memberships  Opens memberships and records their spans.
     * @param  Households  $households  The household a family plan covers.
     * @param  PlanService  $plans  The plans the map names.
     * @param  SettingsReader  $settings  The plan map.
     * @param  ImportLinks  $links  The links.
     */
    public function __construct(
        private ConnectionInterface $database,
        private Memberships $memberships,
        private Households $households,
        private PlanService $plans,
        private SettingsReader $settings,
        private ImportLinks $links,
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
     * household's membership is placed from its payer's record before its members' are linked to it.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  list<ImportedRecord>  $records  The records, in the source's order.
     * @param  array<string, Plan>  $planMap  The source's plans mapped to plans here.
     * @param  ImportTally  $tally  What the run has done.
     */
    public function placeAll(int $providerId, array $records, array $planMap, ImportTally $tally): void
    {
        $members = [];
        foreach ($records as $record) {
            if (! $this->place($providerId, $record, $planMap, $tally, false)) {
                $members[] = $record;
            }
        }
        foreach ($members as $record) {
            $this->place($providerId, $record, $planMap, $tally, true);
        }
    }

    /**
     * Place one record of memberships.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  ImportedRecord  $record  The record.
     * @param  array<string, Plan>  $planMap  The source's plans mapped to plans here.
     * @param  ImportTally  $tally  What the run has done.
     * @param  bool  $payersPlaced  Whether every payer's record has been placed already.
     * @return bool Whether it was placed or listed; false for a household member's record that waits
     *              until the payers' records are placed, of which nothing is written or counted yet.
     */
    private function place(int $providerId, ImportedRecord $record, array $planMap, ImportTally $tally, bool $payersPlaced): bool
    {
        $imported = ImportedMembership::from($record);
        if (is_string($imported)) {
            $tally->read(ImportKind::Memberships, $record->outsideId);
            $tally->unplaced(ImportKind::Memberships->value, $record->outsideId, $imported);

            return true;
        }
        $plan = $planMap[$imported->planReference] ?? null;
        $link = $this->links->find($providerId, ImportLinkKind::Membership, $imported->outsideId);
        $membership = $link === null ? null : Membership::query()->whereKey($link->localId())->first();
        $personLink = $this->links->find($providerId, ImportLinkKind::Person, $imported->personReference);
        $holder = $personLink === null ? null : Person::query()->whereKey($personLink->localId())->first();
        $household = $membership === null && $holder !== null && $plan !== null && $plan->isFamilyPlan() ? $this->households->of($holder) : null;
        $memberOf = $household !== null && $this->households->payer($household)->id !== $holder->id ? $household : null;
        $shared = $memberOf === null ? null : $this->householdMembership($memberOf, $plan);
        if ($memberOf !== null && $shared === null && ! $payersPlaced) {
            return false;
        }
        $tally->read(ImportKind::Memberships, $record->outsideId);
        if ($membership !== null) {
            if ($plan === null || $membership->plan_id !== $plan->id) {
                $tally->unplaced(ImportKind::Memberships->value, $imported->outsideId, 'Its plan at the source is not the plan of the membership it is linked to.');
                $tally->membership($plan?->id, $membership->id, $imported->standing);

                return true;
            }
            if ($holder !== null && $membership->person_id !== $holder->id) {
                // A household member's record, linked to the membership its payer's record brings: never written from.
                $tally->count(ImportOutcome::Unchanged);
                $tally->membership($plan->id, $membership->id, $imported->standing);

                return true;
            }
            $this->settle($tally, $plan, $imported, fn (): array => $this->update($providerId, $imported, $membership, false));

            return true;
        }
        if ($holder === null || $plan === null) {
            $tally->unplaced(ImportKind::Memberships->value, $imported->outsideId, $holder === null ? 'The person who holds it is not placed.' : 'No plan here is mapped to its plan.');
            $tally->membership($plan?->id, null, $imported->standing);

            return true;
        }
        if ($memberOf !== null) {
            if ($shared === null) {
                $payerPlaced = $this->links->isLinked($providerId, ImportLinkKind::Person, $this->households->payer($memberOf)->id);
                $tally->unplaced(ImportKind::Memberships->value, $imported->outsideId, $payerPlaced
                    ? 'Its household has no membership on this plan from the record of the person who pays for it.'
                    : 'The person who pays for its household is not placed.');
                $tally->membership($plan->id, null, $imported->standing);

                return true;
            }
            $this->settle($tally, $plan, $imported, function () use ($providerId, $imported, $shared): array {
                $this->links->link($providerId, ImportLinkKind::Membership, $imported->outsideId, $shared->id);

                return [ImportOutcome::Changed, $shared->id];
            });

            return true;
        }

        $candidates = Membership::query()->where('person_id', $holder->id)->where('plan_id', $plan->id)->orderBy('id')->get()
            ->filter(fn (Membership $candidate): bool => ! $this->links->isLinked($providerId, ImportLinkKind::Membership, $candidate->id))->values();
        if ($candidates->count() > 1) {
            $tally->unplaced(ImportKind::Memberships->value, $imported->outsideId, $candidates->count().' memberships on record match it, and none is chosen for it.');
            $tally->membership($plan->id, null, $imported->standing);

            return true;
        }
        $matched = $candidates->first();
        if ($matched instanceof Membership) {
            $this->settle($tally, $plan, $imported, fn (): array => $this->update($providerId, $imported, $matched, true));

            return true;
        }
        $this->settle($tally, $plan, $imported, fn (): array => $this->open($providerId, $imported, $holder, $plan));

        return true;
    }

    /**
     * The membership on a plan that covers a household and that an import source bills, the oldest
     * where there were ever more.
     *
     * @param  Household  $household  The household.
     * @param  Plan  $plan  The plan.
     */
    private function householdMembership(Household $household, Plan $plan): ?Membership
    {
        return Membership::query()->where('household_id', $household->id)->where('plan_id', $plan->id)->orderBy('id')->get()
            ->first(static fn (Membership $membership): bool => $membership->isInChargeElsewhere());
    }

    /**
     * Run one record's writes in a transaction of its own, and count what came of them.
     *
     * @param  ImportTally  $tally  What the run has done.
     * @param  Plan  $plan  The plan here the record maps to.
     * @param  ImportedMembership  $imported  The record.
     * @param  \Closure(): array{0: ImportOutcome, 1: int}  $writes  The writes, which answer what came of them and the membership.
     */
    private function settle(ImportTally $tally, Plan $plan, ImportedMembership $imported, \Closure $writes): void
    {
        $membershipId = null;
        try {
            [$outcome, $membershipId] = $this->database->transaction($writes);
        } catch (RecordRefused) {
            $outcome = ImportOutcome::Refused;
        }
        $tally->count($outcome);
        $tally->membership($plan->id, $membershipId, $imported->standing);
    }

    /**
     * Open a membership the source bills, link it and record its span.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  ImportedMembership  $imported  The record.
     * @param  Person  $holder  Who holds it, placed.
     * @param  Plan  $plan  Its plan here.
     * @return array{0: ImportOutcome, 1: int}
     *
     * @throws RecordRefused When the writer refuses it.
     */
    private function open(int $providerId, ImportedMembership $imported, Person $holder, Plan $plan): array
    {
        $household = $plan->isFamilyPlan() ? $this->households->of($holder) : null;
        $opened = $this->memberships->open(new NewMembership($holder, $plan, household: $household, billedBy: MembershipBiller::ImportSource));
        if ($opened instanceof Refusal) {
            throw new RecordRefused($opened);
        }
        $this->links->link($providerId, ImportLinkKind::Membership, $imported->outsideId, $opened->id);
        $this->recordSpan($opened, $imported);

        return [ImportOutcome::Made, $opened->id];
    }

    /**
     * Bring a membership on record up to date, linking it first where it was matched: this system's own
     * is left as it is and counted refused (MIG-25).
     *
     * @param  int  $providerId  The source's provider record.
     * @param  ImportedMembership  $imported  The record.
     * @param  Membership  $membership  The membership here.
     * @param  bool  $matched  Whether it was matched, and so is not linked yet.
     * @return array{0: ImportOutcome, 1: int}
     *
     * @throws RecordRefused When the writer refuses a span.
     */
    private function update(int $providerId, ImportedMembership $imported, Membership $membership, bool $matched): array
    {
        if ($matched) {
            $this->links->link($providerId, ImportLinkKind::Membership, $imported->outsideId, $membership->id);
        }
        if (! $membership->isInChargeElsewhere()) {
            return [ImportOutcome::Refused, $membership->id];
        }

        return [$this->recordSpan($membership, $imported) || $matched ? ImportOutcome::Changed : ImportOutcome::Unchanged, $membership->id];
    }

    /**
     * Record the source's paid span unless one with the same days is recorded already, and say whether
     * one was recorded.
     *
     * @param  Membership  $membership  The membership, which the source bills.
     * @param  ImportedMembership  $imported  What the source gives.
     *
     * @throws RecordRefused When the writer refuses it.
     */
    private function recordSpan(Membership $membership, ImportedMembership $imported): bool
    {
        if ($imported->startsOn === null) {
            return false;
        }
        $recorded = MembershipPeriod::query()->where('membership_id', $membership->id)->where('starts_on', $imported->startsOn);
        $imported->paidThrough === null ? $recorded->whereNull('paid_through') : $recorded->where('paid_through', $imported->paidThrough);
        if ($recorded->exists()) {
            return false;
        }
        $period = $this->memberships->recordPeriod($membership, $imported->startsOn, $imported->paidThrough, MembershipWriter::Import);
        if ($period instanceof Refusal) {
            throw new RecordRefused($period);
        }

        return true;
    }
}
