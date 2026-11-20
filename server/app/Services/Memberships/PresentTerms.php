<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\PlanChangeState;
use App\Enums\Memberships\PlanTerm;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPlanChange;
use App\Services\Billing\BillingDays;
use App\Services\Ledger\LedgerReader;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Proration;
use App\Support\Billing\Term;
use App\Support\Ledger\LineFigures;
use App\Support\Memberships\Money;
use App\Support\Memberships\UnusedPart;
use App\Support\Pricing\Millionths;
use Illuminate\Database\Eloquent\Builder;

/**
 * The present term of a membership billed here, as the ledger holds it (docs/design.md PAY-38, PAY-42,
 * PAY-43, R645): the one place the line that pays for the term holding today is found, what it still stands
 * at is read, the term it pays for is counted, and what is left of it from today is worked out. A change of
 * plan prices its credit from these, and a person who ends a membership of their own to take a place on
 * another payer's plan is given back {@see unused()}, so the same days are worked out by one piece of code
 * (P5). It writes nothing; a caller that relies on a figure reads it under the ledger locks of the line's
 * payers.
 */
final readonly class PresentTerms
{
    /**
     * @param  LedgerReader  $ledgerReader  What a line stands at, and its taxes.
     * @param  BillingDays  $billingDays  The billing day of the membership's account.
     * @param  MembershipPlans  $plans  The plan a membership is on today.
     */
    public function __construct(
        private LedgerReader $ledgerReader,
        private BillingDays $billingDays,
        private MembershipPlans $plans,
    ) {}

    /**
     * The line of the ledger that pays for the term holding today: the latest whose days hold today, of this
     * membership's term lines and the charge lines of its changes applied, void or not, so a second change in
     * a term is worked from the first change's charge line and never falls back to an earlier line; null
     * where none is on the ledger here.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $today  Today, `Y-m-d`.
     */
    public function line(Membership $membership, string $today): ?InvoiceLine
    {
        return $this->linesHolding($membership, $today)[0] ?? null;
    }

    /**
     * The lines that may pay for the term holding today, the latest first, void or not: the membership's
     * term lines and the charge lines of its changes applied, whose days hold today.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $today  Today, `Y-m-d`.
     * @return list<InvoiceLine>
     */
    public function linesHolding(Membership $membership, string $today): array
    {
        $applied = MembershipPlanChange::query()->select('public_id')->where('membership_id', $membership->id)->where('state', PlanChangeState::Applied->value);

        return array_values(InvoiceLine::query()
            ->where(static fn (Builder $query): Builder => $query
                ->where(static fn (Builder $term): Builder => $term->where('type', InvoiceLineType::MembershipTerm->value)->where('for_record', $membership->public_id))
                ->orWhere(static fn (Builder $charge): Builder => $charge->where('type', InvoiceLineType::PlanChangeCharge->value)->whereIn('for_record', $applied)))
            ->where('term_starts_on', '<=', $today)->where('term_ends_on', '>=', $today)->orderByDesc('id')->get()->all());
    }

    /**
     * What the present term's line still stands at, tax included ({@see LineFigures::standing()}): nothing
     * for no line, a line void, or one given back whole, so none of those gives anything back (PAY-42, R645).
     *
     * @param  ?InvoiceLine  $line  The present term's line, or null for none.
     */
    public function standing(?InvoiceLine $line): int
    {
        $figures = $line === null ? null : $this->ledgerReader->figures([$line->id])[$line->id];

        return $figures === null || $figures->void ? 0 : max(0, $figures->standing());
    }

    /**
     * The term holding today, as the billing schedule counts it: from the present line's first day, a
     * billing day or the billing day before it; from today's where no line is on the ledger here.
     *
     * @param  BillingDay  $billingDay  The account's billing day.
     * @param  PlanTerm  $length  The plan's term length.
     * @param  ?InvoiceLine  $line  The present term's line.
     * @param  string  $today  Today, `Y-m-d`.
     */
    public function term(BillingDay $billingDay, PlanTerm $length, ?InvoiceLine $line, string $today): Term
    {
        $from = $line === null ? $today : ($line->term_starts_on ?? $today);
        $term = new Term($billingDay, $length, $billingDay->isOn($from) ? $from : $billingDay->onOrBefore($from));

        return $term->covers($today) ? $term : Term::holding($billingDay, $length, $term->firstDay, $today);
    }

    /**
     * What the present term's line stands at before tax, for the whole of its term: its price before tax less
     * what voids, amounts waived, refunds and the later lines that give back part of it took off it, in the
     * same share ({@see LineFigures::standing()}), and where the line paid for only
     * part of the term, as much for the whole term at the same rate. Rounded up, in the member's favor.
     *
     * @param  InvoiceLine  $line  The line.
     * @param  Term  $term  The term it pays for.
     */
    public function wholeTermStanding(InvoiceLine $line, Term $term): int
    {
        $figures = $this->ledgerReader->figures([$line->id])[$line->id];
        $standing = $figures->standing();
        if ($figures->total <= 0 || $standing <= 0 || $line->amount <= 0) {
            return 0;
        }
        $beforeTax = self::ceilDivide($line->amount * $standing, $figures->total);
        $lineStart = $line->term_starts_on ?? $term->firstDay;
        $lineDays = $lineStart <= $term->firstDay ? $term->days : $term->daysLeftFrom($lineStart);

        return $lineDays >= $term->days || $lineDays <= 0 ? $beforeTax : self::ceilDivide($beforeTax * $term->days, $lineDays);
    }

    /**
     * What is left of the present term from today to its end (PAY-38): by {@see Proration::unused()}, on
     * what the term's line stands at before tax for the whole term and never more than the plan's price
     * gives, with each of the line's taxes by its name and rate on that, as a line that gives back part of
     * it carries them (PAY-69), and never more than the line still stands at. Null where nothing is left: no
     * line here holds today (a term the import source billed), the line is void or given back whole, or
     * nothing of it was paid.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $today  Today, `Y-m-d`: the first day not used.
     */
    public function unused(Membership $membership, string $today): ?UnusedPart
    {
        $line = $this->line($membership, $today);
        $standing = $this->standing($line);
        if ($line === null || $standing <= 0) {
            return null;
        }
        $plan = $this->plans->on($membership, $today);
        $term = $this->term($this->billingDays->forMembership($membership) ?? new BillingDay($today), $plan->term, $line, $today);
        $base = min($plan->price_amount, $this->wholeTermStanding($line, $term));
        $beforeTax = Proration::unused($term, $today, new Money($base, $plan->price_currency))->amount->amount;
        $tax = 0;
        foreach (InvoiceLineTax::query()->where('invoice_line_id', $line->id)->orderBy('position')->get() as $charged) {
            $tax += Millionths::shareOf($beforeTax, $charged->rate_millionths);
        }
        $amount = min($standing, $beforeTax + $tax);

        return $amount > 0 ? new UnusedPart(new Money($amount, $plan->price_currency), $line) : null;
    }

    /**
     * An amount above nothing divided by one above nothing, rounded up.
     *
     * @param  int  $numerator  What is divided, not below nothing.
     * @param  int  $denominator  What it is divided by, above nothing.
     */
    private static function ceilDivide(int $numerator, int $denominator): int
    {
        return intdiv($numerator + $denominator - 1, $denominator);
    }
}
