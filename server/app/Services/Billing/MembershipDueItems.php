<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Billing\BilledThing;
use App\Contracts\Billing\DueItemSource;
use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\Memberships\TermPlans;
use App\Contracts\People\Households;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\RenewalHoldReason;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Memberships\Standing;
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
use App\Support\Billing\Proration;
use App\Support\Billing\Term;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Memberships\MembershipFacts;
use App\Support\Seams\RenewalHolds;
use Illuminate\Database\Eloquent\Builder;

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
    private const array BILLED_IN = [Standing::Good, Standing::Grace];

    /** Why a term is left out that was not invoiced before its membership lapsed. */
    private const string LAPSED_FIRST = 'Its membership lapsed before this term was invoiced, so it is not invoiced.';

    /**
     * @param  MembershipStandings  $standings  Each membership's facts and own standing.
     * @param  TermPlans  $plans  The plan each term is billed at.
     * @param  Households  $households  Who pays for a household.
     * @param  BillingDays  $billingDays  Each account's billing day.
     * @param  RenewalHolds  $holds  Why a membership is not renewed by itself.
     * @param  LedgerReader  $ledger  The lines of a membership still owed on.
     * @param  MembershipDays  $days  Now, in the organization's days.
     * @param  FreeMonthCounts  $freeMonths  The free months each membership has left.
     */
    public function __construct(
        private MembershipStandings $standings,
        private TermPlans $plans,
        private Households $households,
        private BillingDays $billingDays,
        private RenewalHolds $holds,
        private LedgerReader $ledger,
        private MembershipDays $days,
        private FreeMonthCounts $freeMonths,
    ) {}

    /**
     * The payers with a membership's term due on a day, or before it and not yet invoiced.
     *
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  MembershipBiller  $biller  Who bills the memberships asked about.
     * @return list<string>
     */
    #[\Override]
    public function payersDue(string $onDay, MembershipBiller $biller): array
    {
        $payers = [];
        foreach ($this->evaluate($onDay, $biller, null) as $due) {
            if ($due['heldBecause'] === null) {
                $payers[$due['payer']->public_id] = true;
            }
        }

        return array_map(strval(...), array_keys($payers));
    }

    /**
     * The terms of one payer's memberships due on a day, or before it and not yet invoiced.
     *
     * @param  string  $payerPersonId  The payer's public id.
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  MembershipBiller  $biller  Who bills the memberships asked about.
     * @return list<DueItem>
     */
    #[\Override]
    public function itemsDue(string $payerPersonId, string $onDay, MembershipBiller $biller): array
    {
        $items = [];
        foreach ($this->evaluate($onDay, $biller, $payerPersonId) as $due) {
            if ($due['heldBecause'] === null) {
                $items[] = $this->itemOf($due['membership'], $due['from'], $due['freeMonths'][0] ?? null);
            }
        }

        return $items;
    }

    /**
     * Every membership one payer pays for that has not ended, with its present term, how it stands, its
     * last day paid for and the day its next term falls due, where one will.
     *
     * @param  string  $payerPersonId  The payer's public id.
     * @param  string  $onDay  The day the answer is for, `Y-m-d`.
     * @return list<BilledThing>
     */
    #[\Override]
    public function billedThings(string $payerPersonId, string $onDay): array
    {
        $memberships = $this->candidates(null, $payerPersonId);
        $at = $this->days->momentOf($onDay);
        $standings = $this->standings->ownStandingsAt($memberships, $at);
        $facts = $this->standings->factsOf($memberships);
        $freeMonths = $this->freeMonths->reasonsLeftOf(array_values(array_filter($memberships, static fn (Membership $membership): bool => $membership->billed_by === MembershipBiller::Here)));
        $things = [];
        foreach ($memberships as $membership) {
            $standing = $standings[$membership->id];
            if ($standing === Standing::Ended) {
                continue;
            }
            $own = $facts[$membership->id];
            $paidThrough = $own->paidThrough();
            $plan = $this->planFor($membership, $onDay);
            $nextDueOn = $this->renews($membership, $own) && $paidThrough !== null ? self::nextTermStartsOn($paidThrough) : null;
            $things[] = new BilledThing(
                InvoiceLineType::MembershipTerm,
                $membership->public_id,
                $plan->name.' membership',
                self::termHolding($own, $onDay),
                self::wordsOf($standing),
                $paidThrough,
                $nextDueOn,
                $nextDueOn === null ? null : $this->chargedOn($membership, $nextDueOn, $freeMonths[$membership->id] ?? []),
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
        foreach ($this->evaluate($onDay, $biller, null) as $due) {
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
        foreach ($this->evaluate($through, MembershipBiller::Here, null) as $due) {
            if ($due['heldBecause'] !== null) {
                continue;
            }
            $renewsOn = $this->chargedOn($due['membership'], $due['from'], $due['freeMonths']);
            if ($renewsOn !== null && $renewsOn > $after && $renewsOn <= $through) {
                $renewing[] = ['membership' => $due['membership'], 'payer' => $due['payer'], 'renewsOn' => $renewsOn, 'plan' => $this->planFor($due['membership'], $renewsOn)];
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
        $terms = [];
        foreach ($this->evaluate($through, MembershipBiller::Here, $payerPersonId) as $due) {
            if ($due['heldBecause'] !== null || $due['freeMonths'] === []) {
                continue;
            }
            foreach (array_slice($this->termsFrom($due['membership'], $due['from'], $due['freeMonths']), 1) as $term) {
                if ($term->term !== null && $term->term->startsOn <= $through) {
                    $terms[] = $term;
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
        foreach ($this->evaluate($through, MembershipBiller::Here, null) as $due) {
            if ($due['lapsedFirst'] || $due['from'] < $from) {
                continue;
            }
            $reasons = $this->holds->heldFor($due['membership'], $due['from']);
            if ($reasons !== []) {
                $held[] = ['membership' => $due['membership'], 'payer' => $due['payer'], 'renewsOn' => $due['from'], 'reasons' => $reasons, 'item' => $this->itemOf($due['membership'], $due['from'], $due['freeMonths'][0] ?? null)];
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
        $facts = $this->standings->factsOf([$membership])[$membership->id];
        $paidThrough = $facts->paidThrough();

        return $paidThrough !== null && $this->renews($membership, $facts) ? self::nextTermStartsOn($paidThrough) : null;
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

        return $renewsOn === null ? null : $this->chargedOn($membership, $renewsOn, $this->freeMonths->reasonsLeftOf([$membership])[$membership->id]);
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
        $facts = $this->standings->factsOf([$membership])[$membership->id];
        $paidThrough = $facts->paidThrough();

        return $paidThrough !== null && $this->renews($membership, $facts) ? $this->itemOf($membership, self::nextTermStartsOn($paidThrough)) : null;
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
        if ($membership->household_id !== null) {
            $household = Household::query()->whereKey($membership->household_id)->first() ?? throw new \LogicException('A membership\'s household is always on file.');

            return $this->households->payer($household);
        }

        return Person::query()->whereKey($membership->payer_person_id)->first() ?? throw new \LogicException('A membership\'s payer is always on file.');
    }

    /**
     * The memberships billed by a biller whose next term is due on or before a day, each with its payer,
     * the first day of that term, and why it is held, or null where it is billed: one whose own standing is
     * good or grace, or whose term starts on that day whatever the plan's grace, is billed; one that lapsed
     * with that term never invoiced is held, and said to have lapsed first. Each carries the reason of each
     * free month it has left, in the order they are used, where it is billed here; none otherwise.
     *
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  MembershipBiller  $biller  Who bills them.
     * @param  ?string  $payerPersonId  Only those of this payer; null for every payer.
     * @return list<array{membership: Membership, payer: Person, from: string, heldBecause: ?string, lapsedFirst: bool, freeMonths: list<string>}>
     */
    private function evaluate(string $onDay, MembershipBiller $biller, ?string $payerPersonId): array
    {
        $memberships = $this->candidates($biller, $payerPersonId);
        $facts = $this->standings->factsOf($memberships);
        $due = [];
        foreach ($memberships as $membership) {
            $own = $facts[$membership->id];
            $paidThrough = $own->paidThrough();
            if ($paidThrough === null || ! $this->renews($membership, $own)) {
                continue;
            }
            $from = self::nextTermStartsOn($paidThrough);
            if ($from > $onDay) {
                continue;
            }
            $payer = $this->payerOf($membership);
            if ($payerPersonId !== null && $payer->public_id !== $payerPersonId) {
                continue;
            }
            $due[] = ['membership' => $membership, 'payer' => $payer, 'from' => $from];
        }
        $dueMemberships = array_map(static fn (array $one): Membership => $one['membership'], $due);
        $standings = $this->standings->ownStandingsAt($dueMemberships, $this->days->now());
        $freeMonths = $biller === MembershipBiller::Here ? $this->freeMonths->reasonsLeftOf($dueMemberships) : [];
        $evaluated = [];
        foreach ($due as $one) {
            $standing = $standings[$one['membership']->id];
            $free = $freeMonths[$one['membership']->id] ?? [];
            if (self::billsInStanding($standing, $one['from'], $onDay)) {
                $evaluated[] = [...$one, 'heldBecause' => $this->heldBecause($one['membership'], $onDay), 'lapsedFirst' => false, 'freeMonths' => $free];
            } elseif ($standing === Standing::Lapsed && ! $this->termRaised($one['membership'], $one['from'])) {
                $evaluated[] = [...$one, 'heldBecause' => self::LAPSED_FIRST, 'lapsedFirst' => true, 'freeMonths' => $free];
            }
        }

        return $evaluated;
    }

    /**
     * Whether a line was raised for a membership's term that starts on a day, on any invoice.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $startsOn  The term's first day, `Y-m-d`.
     */
    private function termRaised(Membership $membership, string $startsOn): bool
    {
        return InvoiceLine::query()->where('type', InvoiceLineType::MembershipTerm->value)->where('for_record', $membership->public_id)->where('term_starts_on', $startsOn)->exists();
    }

    /**
     * Why a membership whose term is due is not billed on a day; null where it is.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $onDay  The day, `Y-m-d`.
     */
    private function heldBecause(Membership $membership, string $onDay): ?string
    {
        $reasons = $this->holds->reasonsFor($membership, $onDay);
        if ($reasons !== []) {
            return implode(' ', $reasons);
        }
        if ($this->lastTermUnpaid($membership)) {
            return 'Its last term is not paid yet, so it is not invoiced again.';
        }

        return null;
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
        $open = $this->ledger->openLinesFor(InvoiceLineType::MembershipTerm, $membership->public_id);
        if ($open === []) {
            return false;
        }

        return Invoice::query()->whereIn('id', array_map(static fn (InvoiceLine $line): int => $line->invoice_id, $open))->where('brought_by_import', false)->exists();
    }

    /**
     * Whether a membership is renewed when its paid days run out: billed by a biller, not sponsored, not
     * canceled, and with no end before its next term.
     *
     * @param  Membership  $membership  The membership.
     * @param  MembershipFacts  $facts  Its facts.
     */
    private function renews(Membership $membership, MembershipFacts $facts): bool
    {
        return self::renewsAfter($membership, $facts->paidThrough());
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
     * @param  Standing  $standing  The membership's own standing now, its holder's suspension left out.
     * @param  string  $from  The term's first day, `Y-m-d`.
     * @param  string  $onDay  The day the run bills for, `Y-m-d`.
     */
    public static function billsInStanding(Standing $standing, string $from, string $onDay): bool
    {
        return in_array($standing, self::BILLED_IN, true) || $from === $onDay;
    }

    /**
     * The day a membership's next term starts and falls due: the day after its last day paid for.
     *
     * @param  string  $paidThrough  Its last day paid for, `Y-m-d`.
     */
    public static function nextTermStartsOn(string $paidThrough): string
    {
        return MembershipFacts::addDays($paidThrough, 1);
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
     * and only those one payer pays for, where one is named: of one person they pay for, and of a
     * household they pay for.
     *
     * @param  ?MembershipBiller  $biller  Who bills them; null for every biller and every membership.
     * @param  ?string  $payerPersonId  Only those this payer pays for, by public id; null for every payer.
     * @return list<Membership>
     */
    private function candidates(?MembershipBiller $biller, ?string $payerPersonId = null): array
    {
        $query = Membership::query()->orderBy('id');
        if ($biller !== null) {
            $query->where('billed_by', $biller->value)->whereNull('assignment_reason')->whereNull('canceled_at');
        }
        if ($payerPersonId !== null) {
            $payer = Person::query()->where('public_id', $payerPersonId)->first();
            if ($payer === null) {
                return [];
            }
            $query->where(static fn (Builder $paidBy): Builder => $paidBy
                ->where(static fn (Builder $own): Builder => $own->whereNull('household_id')->where('payer_person_id', $payer->id))
                ->orWhereIn('household_id', Household::query()->where('payer_person_id', $payer->id)->select('id')));
        }

        return array_values($query->get()->all());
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
     * @param  ?string  $freeMonthReason  The reason of the free month that covers it; null where none does.
     */
    private function itemOf(Membership $membership, string $from, ?string $freeMonthReason = null): DueItem
    {
        $plan = $this->planFor($membership, $from);
        $billingDay = $this->billingDays->forMembership($membership) ?? new BillingDay($from);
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
     * @return non-empty-list<DueItem>
     */
    private function termsFrom(Membership $membership, string $from, array $freeMonths): array
    {
        $terms = [];
        foreach ($freeMonths as $reason) {
            $item = $this->itemOf($membership, $from, $reason);
            $terms[] = $item;
            if ($item->term === null) {
                throw new \LogicException('A membership\'s term pays for days.');
            }
            $from = self::nextTermStartsOn($item->term->endsOn);
            if ($membership->ends_on !== null && $from > $membership->ends_on) {
                return $terms;
            }
        }
        $terms[] = $this->itemOf($membership, $from);

        return $terms;
    }

    /**
     * The day a membership whose next term starts on a day is next charged its price: that day, or, where
     * free months are left, the day of the first term past them. Null where it ends before one.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $from  The first day of its next term, `Y-m-d`.
     * @param  list<string>  $freeMonths  The reason of each month left, in the order they are used.
     */
    private function chargedOn(Membership $membership, string $from, array $freeMonths): ?string
    {
        if ($freeMonths === []) {
            return $from;
        }
        $last = array_last($this->termsFrom($membership, $from, $freeMonths));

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
        return $this->plans->planFor($membership, $termStartsOn);
    }

    /**
     * The paid span that holds a day, or the last one before it; null where there is none.
     *
     * @param  MembershipFacts  $facts  The membership's facts.
     * @param  string  $onDay  The day, `Y-m-d`.
     */
    private static function termHolding(MembershipFacts $facts, string $onDay): ?LineTerm
    {
        $holding = null;
        foreach ($facts->spans as $span) {
            if ($span->startsOn <= $onDay && $span->paidThrough !== null) {
                $holding = $holding === null || $span->startsOn >= $holding->startsOn ? new LineTerm($span->startsOn, $span->paidThrough) : $holding;
            }
        }

        return $holding;
    }

    /**
     * A standing, in plain words for the payer.
     *
     * @param  Standing  $standing  The standing.
     */
    private static function wordsOf(Standing $standing): string
    {
        return match ($standing) {
            Standing::Pending => 'waiting to start',
            Standing::Good => 'in good standing',
            Standing::Grace => 'in its grace period',
            Standing::Lapsed => 'lapsed',
            Standing::Suspended => 'suspended',
            Standing::Ended => 'ended',
        };
    }
}
