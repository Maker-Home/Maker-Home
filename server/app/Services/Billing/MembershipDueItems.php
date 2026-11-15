<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Billing\BilledThing;
use App\Contracts\Billing\DueItemSource;
use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\Memberships\TermPlans;
use App\Contracts\People\Households;
use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\Standing;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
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
 * It leaves out, as never due: a membership another biller bills, one an admin assigned without charge
 * (MEM-11, which nothing bills, so nothing holds a reduced amount: question 78), one canceled (MEM-9,
 * which runs to the end of what is paid and is charged no more), one whose end falls before its next
 * term, one with no last day paid for, and one that is neither good, in grace nor paused now: lapsed,
 * ended or not yet started, which a member comes back from by joining again (PAY-29). It leaves out, as
 * due and held, each with its reason for the
 * billing run: one paused now, one under a renewal hold
 * ({@see RenewalHolds}), and one whose last term raised here is still unpaid, which is not invoiced again
 * until that term is paid or the membership ends. A line of an invoice an import brought never holds a
 * renewal back. It reads everything when asked and writes nothing.
 */
final readonly class MembershipDueItems implements DueItemSource
{
    /** The standings in which a membership's next term is billed; a paused one is held, and any other is not due. */
    private const array BILLED_IN = [Standing::Good, Standing::Grace];

    /**
     * @param  MembershipStandings  $standings  Each membership's facts and own standing.
     * @param  TermPlans  $plans  The plan each term is billed at.
     * @param  Households  $households  Who pays for a household.
     * @param  BillingDays  $billingDays  Each account's billing day.
     * @param  RenewalHolds  $holds  Why a membership is not renewed by itself.
     * @param  LedgerReader  $ledger  The lines of a membership still owed on.
     * @param  MembershipDays  $days  Now, in the organization's days.
     */
    public function __construct(
        private MembershipStandings $standings,
        private TermPlans $plans,
        private Households $households,
        private BillingDays $billingDays,
        private RenewalHolds $holds,
        private LedgerReader $ledger,
        private MembershipDays $days,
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
                $items[] = $this->itemOf($due['membership'], $due['from']);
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
        $things = [];
        foreach ($memberships as $membership) {
            $standing = $standings[$membership->id];
            if ($standing === Standing::Ended) {
                continue;
            }
            $own = $facts[$membership->id];
            $paidThrough = $own->paidThrough();
            $plan = $this->planFor($membership, $onDay);
            $things[] = new BilledThing(
                InvoiceLineKind::MembershipTerm,
                $membership->public_id,
                $plan->name.' membership',
                self::termHolding($own, $onDay),
                self::wordsOf($standing),
                $paidThrough,
                $this->renews($membership, $own) && $paidThrough !== null ? MembershipFacts::addDays($paidThrough, 1) : null,
            );
        }

        return $things;
    }

    /**
     * The memberships whose term is due on a day and that are held, each with its payer and why, for the
     * billing run to say what it left out.
     *
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  MembershipBiller  $biller  Who bills the memberships asked about.
     * @return list<array{membership: Membership, payer: Person, why: string}>
     */
    public function heldOn(string $onDay, MembershipBiller $biller): array
    {
        $held = [];
        foreach ($this->evaluate($onDay, $biller, null) as $due) {
            if ($due['heldBecause'] !== null) {
                $held[] = ['membership' => $due['membership'], 'payer' => $due['payer'], 'why' => $due['heldBecause']];
            }
        }

        return $held;
    }

    /**
     * The memberships whose next term falls due after one day and on or before another, and that will be
     * renewed then as things stand now, each with its payer, the day and the plan it renews at.
     *
     * @param  string  $after  The day after which, `Y-m-d`.
     * @param  string  $through  The last day, `Y-m-d`.
     * @return list<array{membership: Membership, payer: Person, renewsOn: string, plan: Plan}>
     */
    public function renewingBetween(string $after, string $through): array
    {
        $renewing = [];
        foreach ($this->evaluate($through, MembershipBiller::Here, null) as $due) {
            if ($due['heldBecause'] === null && $due['from'] > $after) {
                $renewing[] = ['membership' => $due['membership'], 'payer' => $due['payer'], 'renewsOn' => $due['from'], 'plan' => $this->planFor($due['membership'], $due['from'])];
            }
        }

        return $renewing;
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

        return $paidThrough !== null && $this->renews($membership, $facts) ? MembershipFacts::addDays($paidThrough, 1) : null;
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
     * the first day of that term, and why it is held, or null where it is billed.
     *
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  MembershipBiller  $biller  Who bills them.
     * @param  ?string  $payerPersonId  Only those of this payer; null for every payer.
     * @return list<array{membership: Membership, payer: Person, from: string, heldBecause: ?string}>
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
            $from = MembershipFacts::addDays($paidThrough, 1);
            if ($from > $onDay) {
                continue;
            }
            $payer = $this->payerOf($membership);
            if ($payerPersonId !== null && $payer->public_id !== $payerPersonId) {
                continue;
            }
            $due[] = ['membership' => $membership, 'payer' => $payer, 'from' => $from];
        }
        $standings = $this->standings->ownStandingsAt(array_map(static fn (array $one): Membership => $one['membership'], $due), $this->days->now());
        $evaluated = [];
        foreach ($due as $one) {
            $standing = $standings[$one['membership']->id];
            if (in_array($standing, self::BILLED_IN, true) || $standing === Standing::Paused) {
                $evaluated[] = [...$one, 'heldBecause' => $this->heldBecause($one['membership'], $standing, $onDay)];
            }
        }

        return $evaluated;
    }

    /**
     * Why a membership whose term is due is not billed on a day; null where it is.
     *
     * @param  Membership  $membership  The membership.
     * @param  Standing  $standing  Its own standing now.
     * @param  string  $onDay  The day, `Y-m-d`.
     */
    private function heldBecause(Membership $membership, Standing $standing, string $onDay): ?string
    {
        if (! in_array($standing, self::BILLED_IN, true)) {
            return 'It is '.self::wordsOf($standing).', so it is not renewed until it resumes.';
        }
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
     * charged or left unpaid. A line of an invoice an import brought is left out.
     *
     * @param  Membership  $membership  The membership.
     */
    private function lastTermUnpaid(Membership $membership): bool
    {
        $open = $this->ledger->openLinesFor(InvoiceLineKind::MembershipTerm, $membership->public_id);
        if ($open === []) {
            return false;
        }

        return Invoice::query()->whereIn('id', array_map(static fn (InvoiceLine $line): int => $line->invoice_id, $open))->where('brought_by_import', false)->exists();
    }

    /**
     * Whether a membership is renewed when its paid days run out: billed by a biller, not assigned, not
     * canceled, and with no end before its next term.
     *
     * @param  Membership  $membership  The membership.
     * @param  MembershipFacts  $facts  Its facts.
     */
    private function renews(Membership $membership, MembershipFacts $facts): bool
    {
        $paidThrough = $facts->paidThrough();
        if ($membership->assignment_kind !== null || $membership->canceled_at !== null || $paidThrough === null) {
            return false;
        }

        return $membership->ends_on === null || MembershipFacts::addDays($paidThrough, 1) <= $membership->ends_on;
    }

    /**
     * The memberships that may be renewed by a biller, or by any biller: neither assigned nor canceled;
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
            $query->where('billed_by', $biller->value)->whereNull('assignment_kind')->whereNull('canceled_at');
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
     * billing day, and otherwise the days up to that day, priced by the day (PAY-33, PAY-43).
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $from  The term's first day, `Y-m-d`.
     */
    private function itemOf(Membership $membership, string $from): DueItem
    {
        $plan = $this->planFor($membership, $from);
        $billingDay = $this->billingDays->forMembership($membership) ?? new BillingDay($from);
        $price = $plan->price();
        if ($billingDay->isOn($from)) {
            $term = new Term($billingDay, $plan->term, $from);
            $amount = $price;
        } else {
            $term = new Term($billingDay, $plan->term, $billingDay->onOrBefore($from));
            $amount = Proration::partTerm($term, $from, $price)->amount;
        }

        return new DueItem(
            InvoiceLineKind::MembershipTerm,
            $membership->public_id,
            "{$plan->name} membership, {$from} to {$term->lastDay}",
            $amount,
            new LineTerm($from, $term->lastDay),
        );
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
            Standing::Paused => 'paused',
            Standing::Suspended => 'suspended',
            Standing::Ended => 'ended',
        };
    }
}
