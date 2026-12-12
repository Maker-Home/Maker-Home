<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Billing\BilledThing;
use App\Contracts\Billing\DueItemSource;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Memberships\TermPlans;
use App\Contracts\People\HouseholdRepository;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\RenewalHoldReason;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\PlanTerm;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\FreeMonthCounts;
use App\Services\Memberships\MembershipDays;
use App\Support\Billing\BillingDay;
use App\Support\Billing\MembershipTermReads;
use App\Support\Billing\Proration;
use App\Support\Billing\Term;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Memberships\MembershipDetails;
use App\Support\Stubs\RenewalHolds;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The memberships, as the billing schedule asks about them (docs/design.md PAY-6, PAY-7, PAY-33, MEM-11,
 * MIG-14, MIG-27): the source of `membershipTerm`. A membership's next term falls due on the day after
 * its last day paid for, and on every day after it until that term is invoiced, so a day the schedule
 * missed is billed by its next run. Who pays is the household's payer where the membership covers a
 * household, and its own payer otherwise (R207). The plan a term is billed at is the one {@see TermPlans}
 * answers for that term, at its list price; a term that does not start on its account's billing day is
 * billed for the days up to that day, so it falls into step (PAY-33, PAY-43).
 *
 * It leaves out, as never due: a membership another biller bills, one an admin sponsored, without charge
 * (MEM-11, which nothing bills, so nothing holds a reduced amount: question 78), one canceled (MEM-9,
 * which runs to the end of what is paid and is charged no more), one whose end falls before its next
 * term, one with no last day paid for, and one that is neither good nor in grace now and whose term does
 * not start on the day asked: lapsed, ended or not yet started, which a member comes back from by joining
 * again (PAY-29). A term is billed on the day it falls due whatever the plan's grace, so a plan with no
 * grace renews. It leaves out, as due and held, each with its reason for the billing run: one under a
 * renewal hold ({@see RenewalHolds}); one whose last term raised here is still unpaid, which is not
 * invoiced again until that term is paid or the membership ends; and one that lapsed before its term was
 * invoiced, written once under the day that term fell due. A line of an invoice an import brought never
 * holds a renewal back. A term that its membership's end falls inside is billed up to that end.
 *
 * A membership billed here with a free month left has its next term marked with the reason of the month it
 * uses, the oldest grant's first, and the price rule of free months takes it off whole (PAY-73). A monthly
 * term is the term it always is; a longer term is one month in its place, to the day before the billing
 * day after it, priced by the same proration, so each month left moves the next charge of a yearly term
 * one month later and the billing day stays where it is. The day a membership is next charged its price
 * is read past the months left. A membership another biller bills is never marked. It reads
 * everything when asked and writes nothing.
 */
final readonly class MembershipDueItems implements DueItemSource
{
    /** The standings in which a membership's next term is billed; in any other it is not due. */
    private const array BILLED_IN = [MembershipStatus::Good, MembershipStatus::Grace];

    /** Why a term is left out that was not invoiced before its membership lapsed. */
    private const string LAPSED_FIRST = 'Its membership lapsed before this term was invoiced, so it is not invoiced.';

    /**
     * @param  MembershipStatuses  $statuses  Each membership's facts and own standing.
     * @param  TermPlans  $plans  The plan each term is billed at.
     * @param  HouseholdRepository  $households  Who pays for a household.
     * @param  BillingDays  $billingDays  Each account's billing day.
     * @param  RenewalHolds  $holds  Why a membership is not renewed by itself.
     * @param  LedgerReader  $ledger  The lines of a membership still owed on.
     * @param  MembershipDays  $days  Now, in the organization's days.
     * @param  FreeMonthCounts  $freeMonths  The free months each membership has left.
     */
    public function __construct(
        private MembershipStatuses $statuses,
        private TermPlans $plans,
        private HouseholdRepository $households,
        private BillingDays $billingDays,
        private RenewalHolds $holds,
        private LedgerReader $ledger,
        private MembershipDays $days,
        private FreeMonthCounts $freeMonths,
    ) {}

    /**
     * The payers with a membership's term due on a day, or before it and not yet invoiced.
     *
     * @param  string  $date  The day, `Y-m-d`.
     * @param  MembershipBiller  $biller  Who bills the memberships asked about.
     * @return list<string>
     */
    #[\Override]
    public function listPayersDue(string $date, MembershipBiller $biller): array
    {
        $payers = [];
        foreach ($this->evaluate($date, $biller) as $due) {
            if ($due['heldBecause'] === null) {
                $payers[$due['payer']->public_id] = true;
            }
        }

        return array_map(strval(...), array_keys($payers));
    }

    /**
     * The terms of one payer's memberships due on a day, or before it and not yet invoiced: what
     * {@see listItemsDueByPayer()} answers for that payer and day.
     *
     * @param  string  $payerPersonId  The payer's public id.
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  MembershipBiller  $biller  Who bills the memberships asked about.
     * @return list<DueItem>
     */
    public function itemsDue(string $payerPersonId, string $onDay, MembershipBiller $biller): array
    {
        return $this->listItemsDueByPayer([$payerPersonId => [$onDay]], $biller)[$payerPersonId][$onDay] ?? [];
    }

    /**
     * The terms of some payers' memberships due on each day asked of each payer, or before it and not yet
     * invoiced, in a number of statements that does not grow with the payers, the days or the memberships.
     *
     * @param  array<string, list<string>>  $daysByPayer  The days asked of each payer, `Y-m-d`, by the payer's public id.
     * @param  MembershipBiller  $biller  Who bills the memberships asked about.
     * @return array<string, array<string, list<DueItem>>> By the payer's public id, then the day; a payer or a day with nothing due is left out.
     */
    #[\Override]
    public function listItemsDueByPayer(array $daysByPayer, MembershipBiller $biller): array
    {
        $billed = array_values(array_filter($this->evaluate($daysByPayer, $biller), static fn (array $due): bool => $due['heldBecause'] === null));
        $reads = $this->termReads(array_map(static fn (array $due): Membership => $due['membership'], $billed));
        $items = [];
        foreach ($billed as $due) {
            $items[$due['payer']->public_id][$due['onDay']][] = $this->itemOf($due['membership'], $due['from'], $reads, $due['freeMonths'][0] ?? null);
        }

        return $items;
    }

    /**
     * Every membership one payer pays for that has not ended, as {@see listBilledThingsByPayer()} answers it for
     * that payer.
     *
     * @param  string  $payerPersonId  The payer's public id.
     * @param  string  $onDay  The day the answer is for, `Y-m-d`.
     * @return list<BilledThing>
     */
    public function billedThings(string $payerPersonId, string $onDay): array
    {
        return $this->listBilledThingsByPayer([$payerPersonId], $onDay)[$payerPersonId] ?? [];
    }

    /**
     * Every membership each of some payers pays for that has not ended, with its present term, how it
     * stands, its last day paid for and the day its next term falls due, where one will, in a number of
     * statements that does not grow with the payers or their memberships.
     *
     * @param  list<string>  $payerPersonIds  The payers' public ids.
     * @param  string  $date  The day the answer is for, `Y-m-d`.
     * @return array<string, list<BilledThing>> By the payer's public id; a payer with none is left out.
     */
    #[\Override]
    public function listBilledThingsByPayer(array $payerPersonIds, string $date): array
    {
        $memberships = $this->candidates(null, $payerPersonIds);
        $payers = $this->payersOf($memberships);
        $at = $this->days->momentOf($date);
        $statuses = $this->statuses->getOwnStatusesAt($memberships, $at);
        $details = $this->statuses->getDetailsByMembership($memberships);
        $freeMonths = $this->freeMonths->reasonsLeftOf(array_values(array_filter($memberships, static fn (Membership $membership): bool => $membership->billed_by === MembershipBiller::Here)));
        $reads = $this->termReads($memberships);
        $things = [];
        foreach ($memberships as $membership) {
            $status = $statuses[$membership->id];
            if ($status === MembershipStatus::Ended) {
                continue;
            }
            $own = $details[$membership->id];
            $paidThrough = $own->paidThrough();
            $plan = $reads->planFor($membership, $date);
            $nextDueOn = $this->renews($membership, $own) && $paidThrough !== null ? self::nextTermStartsOn($paidThrough) : null;
            $things[$payers[$membership->id]->public_id][] = new BilledThing(
                InvoiceLineType::MembershipTerm,
                $membership->public_id,
                $plan->name.' membership',
                self::termHolding($own, $date),
                self::wordsOf($status),
                $paidThrough,
                $nextDueOn,
                $nextDueOn === null ? null : $this->chargedOn($membership, $nextDueOn, $freeMonths[$membership->id] ?? [], $reads),
            );
        }

        return $things;
    }

    /**
     * The memberships whose term is due on a day and that are held, each with its payer and why, for the
     * billing run to say what it left out: under the day asked, or, for a term not invoiced before its
     * membership lapsed, once, under the day it fell due.
     *
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  MembershipBiller  $biller  Who bills the memberships asked about.
     * @return list<array{membership: Membership, payer: Person, why: string, writtenOn: string, once: bool}>
     */
    public function heldOn(string $onDay, MembershipBiller $biller): array
    {
        $held = [];
        foreach ($this->evaluate($onDay, $biller) as $due) {
            if ($due['heldBecause'] !== null) {
                $held[] = ['membership' => $due['membership'], 'payer' => $due['payer'], 'why' => $due['heldBecause'], 'writtenOn' => $due['lapsedFirst'] ? $due['from'] : $onDay, 'once' => $due['lapsedFirst']];
            }
        }

        return $held;
    }

    /**
     * The memberships next charged their price after one day and on or before another, and that will be
     * renewed then as things stand now, each with its payer, the day and the plan it renews at: the day
     * their next term falls due, or, where free months are left, the day of the first term past them. A
     * renewal a free month covers is not in it.
     *
     * @param  string  $after  The day after which, `Y-m-d`.
     * @param  string  $through  The last day, `Y-m-d`.
     * @return list<array{membership: Membership, payer: Person, renewsOn: string, plan: Plan}>
     */
    public function renewingBetween(string $after, string $through): array
    {
        $renewing = [];
        $billed = array_values(array_filter($this->evaluate($through, MembershipBiller::Here), static fn (array $due): bool => $due['heldBecause'] === null));
        $reads = $this->termReads(array_map(static fn (array $due): Membership => $due['membership'], $billed));
        foreach ($billed as $due) {
            $renewsOn = $this->chargedOn($due['membership'], $due['from'], $due['freeMonths'], $reads);
            if ($renewsOn !== null && $renewsOn > $after && $renewsOn <= $through) {
                $renewing[] = ['membership' => $due['membership'], 'payer' => $due['payer'], 'renewsOn' => $renewsOn, 'plan' => $reads->planFor($due['membership'], $renewsOn)];
            }
        }

        return $renewing;
    }

    /**
     * The terms of a payer's memberships billed here that follow the next term of each, where free months
     * are left, as things stand now: each further term a month left covers, marked, and then the first term
     * charged its price past them, each starting on or before a day. The next term of each is what
     * {@see self::itemsDue()} answers; these are the ones after it that a list of what is coming shows. A
     * membership with no free month left, or whose renewal is held, has none.
     *
     * @param  string  $payerPersonId  The payer's public id.
     * @param  string  $through  The last day a term starts on, `Y-m-d`.
     * @return list<DueItem>
     */
    public function termsPastFreeMonths(string $payerPersonId, string $through): array
    {
        return $this->termsPastFreeMonthsOf([$payerPersonId], $through)[$payerPersonId] ?? [];
    }

    /**
     * The terms past the free months of each of some payers, as {@see termsPastFreeMonths()} answers them
     * for one, in a number of statements that does not grow with the payers or their memberships.
     *
     * @param  list<string>  $payerPersonIds  The payers' public ids.
     * @param  string  $through  The last day a term starts on, `Y-m-d`.
     * @return array<string, list<DueItem>> By the payer's public id; a payer with none is left out.
     */
    public function termsPastFreeMonthsOf(array $payerPersonIds, string $through): array
    {
        $free = array_values(array_filter(
            $this->evaluate(array_fill_keys($payerPersonIds, [$through]), MembershipBiller::Here),
            static fn (array $due): bool => $due['heldBecause'] === null && $due['freeMonths'] !== [],
        ));
        $reads = $this->termReads(array_map(static fn (array $due): Membership => $due['membership'], $free));
        $terms = [];
        foreach ($free as $due) {
            foreach (array_slice($this->termsFrom($due['membership'], $due['from'], $due['freeMonths'], $reads), 1) as $term) {
                if ($term->term !== null && $term->term->startsOn <= $through) {
                    $terms[$due['payer']->public_id][] = $term;
                }
            }
        }

        return $terms;
    }

    /**
     * The memberships billed here whose next term falls due on a day from one day to another, both
     * included, and whose renewal a renewal hold holds on that day, each with its payer, the day, why it is
     * held and the thing it would be billed as were nothing holding it: what the list of renewals expected
     * shows on its day and leaves out of its total. It reads what falls due as {@see self::itemsDue()} does
     * and changes nothing of it.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $through  The last day, `Y-m-d`.
     * @return list<array{membership: Membership, payer: Person, renewsOn: string, reasons: non-empty-list<RenewalHoldReason>, item: DueItem}>
     */
    public function heldBetween(string $from, string $through): array
    {
        $held = [];
        $asked = array_values(array_filter($this->evaluate($through, MembershipBiller::Here), static fn (array $due): bool => ! $due['lapsedFirst'] && $due['from'] >= $from));
        $reasons = $this->holds->heldAmong(array_map(static fn (array $due): array => ['membership' => $due['membership'], 'onDay' => $due['from']], $asked));
        $reads = $this->termReads(array_map(static fn (array $due): Membership => $due['membership'], $asked));
        foreach ($asked as $position => $due) {
            if ($reasons[$position] !== []) {
                $held[] = ['membership' => $due['membership'], 'payer' => $due['payer'], 'renewsOn' => $due['from'], 'reasons' => $reasons[$position], 'item' => $this->itemOf($due['membership'], $due['from'], $reads, $due['freeMonths'][0] ?? null)];
            }
        }

        return $held;
    }

    /**
     * The day a membership billed here renews next, as things stand now; null where it will not.
     *
     * @param  Membership  $membership  The membership.
     */
    public function nextRenewalOf(Membership $membership): ?string
    {
        if ($membership->billed_by !== MembershipBiller::Here) {
            return null;
        }
        $details = $this->statuses->getDetailsByMembership([$membership])[$membership->id];
        $paidThrough = $details->paidThrough();

        return $paidThrough !== null && $this->renews($membership, $details) ? self::nextTermStartsOn($paidThrough) : null;
    }

    /**
     * The day a membership billed here is next charged its price, as things stand now: the day it renews
     * next, or, where free months are left, the day of the first term past them. Null where it will not be.
     *
     * @param  Membership  $membership  The membership.
     */
    public function nextChargedOf(Membership $membership): ?string
    {
        $renewsOn = $this->nextRenewalOf($membership);

        return $renewsOn === null ? null : $this->chargedOn($membership, $renewsOn, $this->freeMonths->reasonsLeftOf([$membership])[$membership->id], $this->termReads([$membership]));
    }

    /**
     * The thing to bill for the next term of a membership whose renewal here is held, as the schedule
     * would bill it were nothing holding it: from the day after its last day paid for, at the plan that
     * term is billed at (PAY-56). It is what a payment its payment company took pays, where nothing raised
     * here is unpaid. Null where the membership is not renewed: assigned, canceled, ended before that term
     * or never paid for.
     *
     * @param  Membership  $membership  The membership.
     */
    public function nextTermOfHeld(Membership $membership): ?DueItem
    {
        $details = $this->statuses->getDetailsByMembership([$membership])[$membership->id];
        $paidThrough = $details->paidThrough();

        return $paidThrough !== null && $this->renews($membership, $details) ? $this->itemOf($membership, self::nextTermStartsOn($paidThrough), $this->termReads([$membership])) : null;
    }

    /**
     * Who pays for a membership: its household's payer where it covers one, its own payer otherwise.
     *
     * @param  Membership  $membership  The membership.
     *
     * @throws \LogicException When its household or its payer is not on file, which neither ever leaves.
     */
    public function payerOf(Membership $membership): Person
    {
        return $this->payersOf([$membership])[$membership->id];
    }

    /**
     * Who pays for each of some memberships, as {@see payerOf()} answers one: the households they cover and
     * the people who pay, each read once for them all.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, Person> By the memberships' row keys.
     *
     * @throws \LogicException When a household or a payer is not on file, which neither ever leaves.
     */
    private function payersOf(array $memberships): array
    {
        $householdKeys = array_values(array_unique(array_filter(array_map(static fn (Membership $membership): ?int => $membership->household_id, $memberships), static fn (?int $key): bool => $key !== null)));
        $households = $householdKeys === [] ? [] : Household::query()->whereIn('id', $householdKeys)->get()->keyBy('id')->all();
        $householdPayers = $this->households->getPayersByHousehold(array_values($households));
        $ownKeys = array_values(array_unique(array_map(static fn (Membership $membership): int => $membership->payer_person_id, array_filter($memberships, static fn (Membership $membership): bool => $membership->household_id === null))));
        $people = $ownKeys === [] ? [] : Person::query()->whereIn('id', $ownKeys)->get()->keyBy('id')->all();
        $payers = [];
        foreach ($memberships as $membership) {
            if ($membership->household_id !== null) {
                if (! isset($households[$membership->household_id])) {
                    throw new \LogicException('A membership\'s household is always on file.');
                }
                $payers[$membership->id] = $householdPayers[$membership->household_id] ?? throw (new ModelNotFoundException)->setModel(Person::class, [$households[$membership->household_id]->payer_person_id]);
            } else {
                $payers[$membership->id] = $people[$membership->payer_person_id] ?? throw new \LogicException('A membership\'s payer is always on file.');
            }
        }

        return $payers;
    }

    /**
     * The memberships billed by a biller whose next term is due on or before a day, each with its payer,
     * the first day of that term, the day asked, and why it is held, or null where it is billed: one whose
     * own standing is good or grace, or whose term starts on that day whatever the plan's grace, is billed;
     * one that lapsed with that term never invoiced is held, and said to have lapsed first. Each carries the
     * reason of each free month it has left, in the order they are used, where it is billed here; none
     * otherwise. A membership is answered once for each day asked of its payer that its term is due by, the
     * memberships in row order and the days in the order asked. Its facts, payers, standings, free months,
     * holds, unpaid terms and terms raised are each read once for every membership and day asked.
     *
     * @param  string|array<string, list<string>>  $days  One day, `Y-m-d`, asked of every payer; or the days asked of each of some payers, by the payer's public id.
     * @param  MembershipBiller  $biller  Who bills them.
     * @return list<array{membership: Membership, payer: Person, from: string, onDay: string, heldBecause: ?string, lapsedFirst: bool, freeMonths: list<string>}>
     */
    private function evaluate(string|array $days, MembershipBiller $biller): array
    {
        $memberships = $this->candidates($biller, is_string($days) ? null : array_map(strval(...), array_keys($days)));
        $details = $this->statuses->getDetailsByMembership($memberships);
        $latest = is_string($days) ? $days : max(['', ...array_merge(...array_values($days))]);
        $renewing = [];
        foreach ($memberships as $membership) {
            $own = $details[$membership->id];
            $paidThrough = $own->paidThrough();
            if ($paidThrough === null || ! $this->renews($membership, $own)) {
                continue;
            }
            $from = self::nextTermStartsOn($paidThrough);
            if ($from <= $latest) {
                $renewing[] = ['membership' => $membership, 'from' => $from];
            }
        }
        $payers = $this->payersOf(array_map(static fn (array $one): Membership => $one['membership'], $renewing));
        $due = [];
        foreach ($renewing as $one) {
            $payer = $payers[$one['membership']->id];
            $asked = is_string($days) ? [$days] : $days[$payer->public_id] ?? [];
            foreach ($asked as $onDay) {
                if ($one['from'] <= $onDay) {
                    $due[] = [...$one, 'payer' => $payer, 'onDay' => $onDay];
                }
            }
        }
        $dueMemberships = [];
        foreach ($due as $one) {
            $dueMemberships[$one['membership']->id] = $one['membership'];
        }
        $dueMemberships = array_values($dueMemberships);
        $statuses = $this->statuses->getOwnStatusesAt($dueMemberships, $this->days->now());
        $freeMonths = $biller === MembershipBiller::Here ? $this->freeMonths->reasonsLeftOf($dueMemberships) : [];
        $billed = array_values(array_filter($due, static fn (array $one): bool => self::isBilledInStatus($statuses[$one['membership']->id], $one['from'], $one['onDay'])));
        $heldBecause = $this->heldBecause($billed);
        $raised = $this->termsRaised(array_values(array_filter($due, static fn (array $one): bool => ! self::isBilledInStatus($statuses[$one['membership']->id], $one['from'], $one['onDay']) && $statuses[$one['membership']->id] === MembershipStatus::Lapsed)));
        $evaluated = [];
        $position = 0;
        foreach ($due as $one) {
            $status = $statuses[$one['membership']->id];
            $free = $freeMonths[$one['membership']->id] ?? [];
            if (self::isBilledInStatus($status, $one['from'], $one['onDay'])) {
                $evaluated[] = [...$one, 'heldBecause' => $heldBecause[$position], 'lapsedFirst' => false, 'freeMonths' => $free];
                $position++;
            } elseif ($status === MembershipStatus::Lapsed && ! isset($raised[$one['membership']->public_id][$one['from']])) {
                $evaluated[] = [...$one, 'heldBecause' => self::LAPSED_FIRST, 'lapsedFirst' => true, 'freeMonths' => $free];
            }
        }

        return $evaluated;
    }

    /**
     * Of some memberships' terms, those a line was raised for, on any invoice, in one statement.
     *
     * @param  list<array{membership: Membership, from: string}>  $terms  Each membership and its term's first day, `Y-m-d`.
     * @return array<string, array<string, true>> By the membership's public id, then the term's first day; a term never raised is left out.
     */
    private function termsRaised(array $terms): array
    {
        if ($terms === []) {
            return [];
        }
        $lines = InvoiceLine::query()->where('type', InvoiceLineType::MembershipTerm->value)
            ->where(static function (Builder $raised) use ($terms): void {
                foreach ($terms as $term) {
                    $raised->orWhere(static fn (Builder $one): Builder => $one->where('for_record', $term['membership']->public_id)->where('term_starts_on', $term['from']));
                }
            })
            ->get(['for_record', 'term_starts_on']);
        $found = [];
        foreach ($lines as $line) {
            if ($line->term_starts_on !== null) {
                $found[$line->for_record][$line->term_starts_on] = true;
            }
        }

        return $found;
    }

    /**
     * Why each membership whose term is due is not billed on the day asked; null where it is: every
     * renewal hold that holds it, and otherwise its last term not paid yet. The holds are asked once for
     * them all, and the unpaid terms read once for those no hold holds.
     *
     * @param  list<array{membership: Membership, onDay: string}>  $asked  Each membership and its day, `Y-m-d`.
     * @return list<?string> In the order asked.
     */
    private function heldBecause(array $asked): array
    {
        $holds = $this->holds->reasonsAmong(array_map(static fn (array $one): array => ['membership' => $one['membership'], 'onDay' => $one['onDay']], $asked));
        $free = [];
        foreach ($asked as $position => $one) {
            if ($holds[$position] === []) {
                $free[$one['membership']->id] = $one['membership'];
            }
        }
        $unpaid = $this->lastTermsUnpaid(array_values($free));
        $why = [];
        foreach ($asked as $position => $one) {
            $why[] = match (true) {
                $holds[$position] !== [] => implode(' ', $holds[$position]),
                isset($unpaid[$one['membership']->id]) => 'Its last term is not paid yet, so it is not invoiced again.',
                default => null,
            };
        }

        return $why;
    }

    /**
     * Whether a line raised here for the membership still owes something: the last term invoiced, being
     * charged or left unpaid. A line of an invoice an import brought is left out. The billing switch asks
     * it before a membership is handed back, so a term invoiced here is never left owed.
     *
     * @param  Membership  $membership  The membership.
     */
    public function lastTermUnpaid(Membership $membership): bool
    {
        return isset($this->lastTermsUnpaid([$membership])[$membership->id]);
    }

    /**
     * Of some memberships, those with a line raised here that still owes something, as
     * {@see lastTermUnpaid()} answers one: the lines still owing of them all, and which of their invoices an
     * import did not bring, each read once.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, true> By the memberships' row keys; one with nothing raised here still owing is left out.
     */
    private function lastTermsUnpaid(array $memberships): array
    {
        $open = $this->ledger->openLinesAmong(InvoiceLineType::MembershipTerm, array_map(static fn (Membership $membership): string => $membership->public_id, $memberships));
        if ($open === []) {
            return [];
        }
        $invoiceKeys = [];
        foreach ($open as $lines) {
            foreach ($lines as $line) {
                $invoiceKeys[$line->invoice_id] = true;
            }
        }
        $raisedHere = array_flip(array_map(intval(...), Invoice::query()->whereIn('id', array_keys($invoiceKeys))->where('brought_by_import', false)->pluck('id')->all()));
        $unpaid = [];
        foreach ($memberships as $membership) {
            foreach ($open[$membership->public_id] ?? [] as $line) {
                if (isset($raisedHere[$line->invoice_id])) {
                    $unpaid[$membership->id] = true;
                    break;
                }
            }
        }

        return $unpaid;
    }

    /**
     * Whether a membership is renewed when its paid days run out: billed by a biller, not sponsored, not
     * canceled, and with no end before its next term.
     *
     * @param  Membership  $membership  The membership.
     * @param  MembershipDetails  $details  Its facts.
     */
    private function renews(Membership $membership, MembershipDetails $details): bool
    {
        return self::renewsAfter($membership, $details->paidThrough());
    }

    /**
     * Whether a membership is renewed when the days it is paid for run out, from its last day paid for:
     * the rule the schedule leaves a membership out by, which the billing switch's list asks of a
     * membership the import source bills now. Not sponsored, not canceled, paid through a day, and with no
     * end before its next term.
     *
     * @param  Membership  $membership  The membership.
     * @param  ?string  $paidThrough  Its last day paid for, `Y-m-d`; null for none.
     */
    public static function renewsAfter(Membership $membership, ?string $paidThrough): bool
    {
        if ($membership->isSponsored() || $membership->canceled_at !== null || $paidThrough === null) {
            return false;
        }

        return $membership->ends_on === null || self::nextTermStartsOn($paidThrough) <= $membership->ends_on;
    }

    /**
     * Whether a run on a day bills a membership's due term by its own standing now: good or in grace, or
     * the term starts on that day, whatever the plan's grace; otherwise it is left out, and held as lapsed
     * first where it lapsed. The one rule the schedule decides by, which the billing switch's list asks of
     * a membership the import source bills now; a renewal hold is decided after it.
     *
     * @param  MembershipStatus  $status  The membership's own standing now, its holder's suspension left out.
     * @param  string  $from  The term's first day, `Y-m-d`.
     * @param  string  $onDay  The day the run bills for, `Y-m-d`.
     */
    public static function isBilledInStatus(MembershipStatus $status, string $from, string $onDay): bool
    {
        return in_array($status, self::BILLED_IN, true) || $from === $onDay;
    }

    /**
     * The day a membership's next term starts and falls due: the day after its last day paid for.
     *
     * @param  string  $paidThrough  Its last day paid for, `Y-m-d`.
     */
    public static function nextTermStartsOn(string $paidThrough): string
    {
        return MembershipDetails::addDays($paidThrough, 1);
    }

    /**
     * Whether a term starting on a day is billed whole on an account's billing day, as against billed
     * only for the days up to that day so it falls into step (PAY-33, PAY-43).
     *
     * @param  BillingDay  $billingDay  The account's billing day.
     * @param  string  $from  The term's first day, `Y-m-d`.
     */
    public static function startsOnBillingDay(BillingDay $billingDay, string $from): bool
    {
        return $billingDay->isOn($from);
    }

    /**
     * The memberships that may be renewed by a biller, or by any biller: neither sponsored nor canceled;
     * and only those some payers pay for, where they are named: of one person they pay for, and of a
     * household they pay for.
     *
     * @param  ?MembershipBiller  $biller  Who bills them; null for every biller and every membership.
     * @param  ?list<string>  $payerPersonIds  Only those these payers pay for, by public id; null for every payer.
     * @return list<Membership>
     */
    private function candidates(?MembershipBiller $biller, ?array $payerPersonIds = null): array
    {
        $query = Membership::query()->orderBy('id');
        if ($biller !== null) {
            $query->where('billed_by', $biller->value)->whereNull('assignment_reason')->whereNull('canceled_at');
        }
        if ($payerPersonIds !== null) {
            $payerKeys = $payerPersonIds === [] ? [] : array_map(intval(...), Person::query()->whereIn('public_id', $payerPersonIds)->pluck('id')->all());
            if ($payerKeys === []) {
                return [];
            }
            $query->where(static fn (Builder $paidBy): Builder => $paidBy
                ->where(static fn (Builder $own): Builder => $own->whereNull('household_id')->whereIn('payer_person_id', $payerKeys))
                ->orWhereIn('household_id', Household::query()->whereIn('payer_person_id', $payerKeys)->select('id')));
        }

        return array_values($query->get()->all());
    }

    /**
     * What pricing the terms of some memberships reads, read once for them all: the plans their terms are
     * billed at and their accounts' billing days.
     *
     * @param  list<Membership>  $memberships  The memberships; one may be given more than once.
     */
    private function termReads(array $memberships): MembershipTermReads
    {
        $unique = [];
        foreach ($memberships as $membership) {
            $unique[$membership->id] = $membership;
        }
        $unique = array_values($unique);

        return new MembershipTermReads($this->plans->getPlanResolver($unique), $this->billingDays->forMemberships($unique));
    }

    /**
     * The thing to bill for a membership's next term: a whole term where it starts on its account's
     * billing day, and otherwise the days up to that day, priced by the day (PAY-33, PAY-43); where the
     * membership's end falls inside the term, only the days up to that end, priced by the day (MEM-9).
     * Where a free month covers it, it is marked with the month's reason, and a term longer than a month
     * is one month in its place: to the day before the billing day after it, priced by the same proration
     * (PAY-73).
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $from  The term's first day, `Y-m-d`.
     * @param  MembershipTermReads  $reads  The plans and billing days read for the call, the membership's among them.
     * @param  ?string  $freeMonthReason  The reason of the free month that covers it; null where none does.
     */
    private function itemOf(Membership $membership, string $from, MembershipTermReads $reads, ?string $freeMonthReason = null): DueItem
    {
        $plan = $reads->planFor($membership, $from);
        $billingDay = $reads->billingDayOf($membership) ?? new BillingDay($from);
        $price = $plan->price();
        $whole = self::startsOnBillingDay($billingDay, $from);
        $firstDay = $whole ? $from : $billingDay->onOrBefore($from);
        $term = new Term($billingDay, $plan->term, $firstDay);
        $termLastDay = $freeMonthReason !== null && $plan->term !== PlanTerm::Monthly ? (new Term($billingDay, PlanTerm::Monthly, $firstDay))->lastDay : $term->lastDay;
        $lastDay = $membership->ends_on !== null && $membership->ends_on < $termLastDay ? $membership->ends_on : $termLastDay;
        $amount = match (true) {
            $lastDay !== $term->lastDay => Proration::partTermThrough($term, $from, $lastDay, $price)->amount,
            $whole => $price,
            default => Proration::partTerm($term, $from, $price)->amount,
        };

        return new DueItem(
            InvoiceLineType::MembershipTerm,
            $membership->public_id,
            "{$plan->name} membership, {$from} to {$lastDay}",
            $amount,
            new LineTerm($from, $lastDay),
            freeMonthReason: $freeMonthReason,
        );
    }

    /**
     * The terms of a membership from a day on, as things stand now: one for each free month left, each
     * marked with its month's reason, and then the first one charged its price; fewer where the membership
     * ends first.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $from  The first day of its next term, `Y-m-d`.
     * @param  list<string>  $freeMonths  The reason of each month left, in the order they are used.
     * @param  MembershipTermReads  $reads  The plans and billing days read for the call, the membership's among them.
     * @return non-empty-list<DueItem>
     */
    private function termsFrom(Membership $membership, string $from, array $freeMonths, MembershipTermReads $reads): array
    {
        $terms = [];
        foreach ($freeMonths as $reason) {
            $item = $this->itemOf($membership, $from, $reads, $reason);
            $terms[] = $item;
            if ($item->term === null) {
                throw new \LogicException('A membership\'s term pays for days.');
            }
            $from = self::nextTermStartsOn($item->term->lastDay());
            if ($membership->ends_on !== null && $from > $membership->ends_on) {
                return $terms;
            }
        }
        $terms[] = $this->itemOf($membership, $from, $reads);

        return $terms;
    }

    /**
     * The day a membership whose next term starts on a day is next charged its price: that day, or, where
     * free months are left, the day of the first term past them. Null where it ends before one.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $from  The first day of its next term, `Y-m-d`.
     * @param  list<string>  $freeMonths  The reason of each month left, in the order they are used.
     * @param  MembershipTermReads  $reads  The plans and billing days read for the call, the membership's among them.
     */
    private function chargedOn(Membership $membership, string $from, array $freeMonths, MembershipTermReads $reads): ?string
    {
        if ($freeMonths === []) {
            return $from;
        }
        $last = array_last($this->termsFrom($membership, $from, $freeMonths, $reads));

        return $last->freeMonthReason === null ? $last->term?->startsOn : null;
    }

    /**
     * The plan a term of the membership starting on a day is billed at.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $termStartsOn  The term's first day, `Y-m-d`.
     */
    public function planFor(Membership $membership, string $termStartsOn): Plan
    {
        return $this->plans->getPlan($membership, $termStartsOn);
    }

    /**
     * The paid span that holds a day, or the last one before it; null where there is none.
     *
     * @param  MembershipDetails  $details  The membership's facts.
     * @param  string  $onDay  The day, `Y-m-d`.
     */
    private static function termHolding(MembershipDetails $details, string $onDay): ?LineTerm
    {
        $holding = null;
        foreach ($details->spans as $span) {
            if ($span->startsOn <= $onDay && $span->paidThrough !== null) {
                $holding = $holding === null || $span->startsOn >= $holding->startsOn ? new LineTerm($span->startsOn, $span->paidThrough) : $holding;
            }
        }

        return $holding;
    }

    /**
     * A standing, in plain words for the payer.
     *
     * @param  MembershipStatus  $status  The standing.
     */
    private static function wordsOf(MembershipStatus $status): string
    {
        return match ($status) {
            MembershipStatus::Pending => 'waiting to start',
            MembershipStatus::Good => 'in good standing',
            MembershipStatus::Grace => 'in its grace period',
            MembershipStatus::Lapsed => 'lapsed',
            MembershipStatus::Suspended => 'suspended',
            MembershipStatus::Ended => 'ended',
        };
    }
}
