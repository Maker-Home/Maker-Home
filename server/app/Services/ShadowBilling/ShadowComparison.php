<?php

declare(strict_types=1);

namespace App\Services\ShadowBilling;

use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\ShadowBilling\ShadowChargeDifference;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Models\People\Household;
use App\Services\Billing\MembershipDueItems;
use App\Services\Imports\ImportRuns;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Billing\Term;
use App\Support\Ledger\PresentPayer;
use App\Support\Memberships\Money;
use App\Support\ShadowBilling\ComparedCharge;
use App\Support\ShadowBilling\ShadowChargeRow;
use App\Support\ShadowBilling\SourceRenewal;
use App\Support\Stubs\RenewalHolds;
use Illuminate\Database\Eloquent\Builder;

/**
 * The comparison of shadow billing (docs/design.md MIG-15, MIG-40, P6): each shadow charge set beside the
 * renewal invoice the import source raised for it, worked out when asked and never stored.
 *
 * A charge is paired with a renewal invoice an import brought for the same payer, the one raised nearest
 * the charge's day and no more than {@see WINDOW_DAYS} days from it; the nearest pairs are made first, and
 * an invoice is paired with one charge at most. A pair differs by `amount` where the prices before tax
 * differ, by `tax` where the taxes do, and by `day` where the source raised its invoice on another day. A
 * charge with no invoice is `notCharged` once a whole import run that wrote what it read has ended after
 * the charge's day, and waits until then. A renewal invoice the source raised from the day shadow billing
 * began, with no charge, is `notExpected`, unless its payer pays for a membership the source bills that
 * shadow billing leaves out that day because a renewal hold holds it, as a legacy subscription does.
 * Tax is its own amount on both sides, so a tax the source charges that the tax table here lacks is a
 * difference before any switch.
 */
final readonly class ShadowComparison
{
    /** The most days apart a charge and the source's invoice are paired. */
    public const int WINDOW_DAYS = 15;

    /**
     * @param  ShadowCharges  $charges  The charges.
     * @param  LedgerReader  $ledger  What each invoice comes to and what was paid of it.
     * @param  ImportRuns  $runs  Whether a whole import run has ended after a day.
     * @param  RenewalHolds  $holds  Which memberships shadow billing leaves out.
     * @param  MembershipDueItems  $dueItems  Who pays for a membership.
     * @param  MembershipDays  $days  The organization's days.
     */
    public function __construct(
        private ShadowCharges $charges,
        private LedgerReader $ledger,
        private ImportRuns $runs,
        private RenewalHolds $holds,
        private MembershipDueItems $dueItems,
        private MembershipDays $days,
    ) {}

    /**
     * Every charge and every renewal invoice of the source since shadow billing began, compared, the
     * newest first.
     *
     * @return list<ComparedCharge>
     */
    public function compare(): array
    {
        $first = $this->charges->firstDay();
        if ($first === null) {
            return [];
        }
        $rows = $this->charges->all();
        $renewals = $this->sourceRenewals(Term::addDays($first, -self::WINDOW_DAYS));
        $pairs = self::pair($rows, $renewals);
        $judgedUntil = $this->judgedUntil();
        $compared = [];
        $paired = [];
        foreach ($rows as $row) {
            $renewal = $pairs[$row->key] ?? null;
            if ($renewal !== null) {
                $paired[$renewal->key] = true;
                $compared[] = new ComparedCharge($row->onDay, $row->payerKey, $row, $renewal, self::differencesOf($row, $renewal));
            } else {
                $judged = $judgedUntil !== null && $judgedUntil > $this->days->momentOf($row->onDay);
                $compared[] = new ComparedCharge($row->onDay, $row->payerKey, $row, null, $judged ? [ShadowChargeDifference::NotCharged] : []);
            }
        }
        $unexpected = array_values(array_filter($renewals, static fn (SourceRenewal $renewal): bool => ! isset($paired[$renewal->key]) && $renewal->raisedOn >= $first));
        $leftOut = $this->leftOutPayers($unexpected);
        foreach ($unexpected as $renewal) {
            if (! ($leftOut[$renewal->payerKey] ?? static fn (string $day): bool => false)($renewal->raisedOn)) {
                $compared[] = new ComparedCharge($renewal->raisedOn, $renewal->payerKey, null, $renewal, [ShadowChargeDifference::NotExpected]);
            }
        }
        usort($compared, static fn (ComparedCharge $one, ComparedCharge $other): int => $other->order() <=> $one->order());

        return $compared;
    }

    /**
     * The renewal invoices an import brought that the source raised after a day, with their figures.
     *
     * @param  string  $after  The day after which, `Y-m-d`.
     * @return list<SourceRenewal>
     */
    private function sourceRenewals(string $after): array
    {
        $invoices = Invoice::query()
            ->where('brought_by_import', true)->where('type', LedgerInvoiceType::Renewal->value)
            ->where('raised_at', '>', $this->days->momentOf($after))
            ->orderBy('id')
            ->select('invoices.*')->selectRaw(PresentPayer::ofInvoice().' as present_payer')
            ->get();
        if ($invoices->isEmpty()) {
            return [];
        }
        $lines = InvoiceLine::query()->whereIn('invoice_id', $invoices->modelKeys())->get(['id', 'invoice_id']);
        $figures = $this->ledger->figures(array_map(static fn (InvoiceLine $line): int => $line->id, array_values($lines->all())));
        $currencies = [];
        foreach ($invoices as $invoice) {
            $currencies[$invoice->id] = $invoice->currency;
        }
        $sums = [];
        foreach ($lines as $line) {
            $own = $figures[$line->id] ?? null;
            if ($own === null) {
                continue;
            }
            $currency = $currencies[$line->invoice_id];
            $sum = $sums[$line->invoice_id] ?? self::nothing($currency);
            $sums[$line->invoice_id] = [
                'total' => $sum['total']->plus(new Money($own->total, $currency)),
                'tax' => $sum['tax']->plus(new Money($own->tax, $currency)),
                'paid' => $own->total > 0 ? $sum['paid']->plus(new Money($own->paid, $currency)) : $sum['paid'],
            ];
        }
        $renewals = [];
        foreach ($invoices as $invoice) {
            $sum = $sums[$invoice->id] ?? self::nothing($invoice->currency);
            $payer = $invoice->getAttribute('present_payer');
            $renewals[] = new SourceRenewal(
                $invoice->id,
                $invoice->public_id,
                is_numeric($payer) ? (int) $payer : $invoice->payer_person_id,
                $this->days->dayOf($invoice->raised_at),
                $sum['total']->minus($sum['tax']),
                $sum['tax'],
                $sum['total'],
                $sum['paid'],
            );
        }

        return $renewals;
    }

    /**
     * Pair each charge with the renewal invoice of the same payer nearest its day, within the window, the
     * nearest pairs first, each invoice once.
     *
     * @param  list<ShadowChargeRow>  $rows  The charges.
     * @param  list<SourceRenewal>  $renewals  The source's renewal invoices.
     * @return array<int, SourceRenewal> The invoice of each charge paired, by the charge's row key.
     */
    private static function pair(array $rows, array $renewals): array
    {
        $byPayer = [];
        foreach ($renewals as $renewal) {
            $byPayer[$renewal->payerKey][] = $renewal;
        }
        $candidates = [];
        foreach ($rows as $row) {
            foreach ($byPayer[$row->payerKey] ?? [] as $renewal) {
                $apart = abs(self::daysBetween($row->onDay, $renewal->raisedOn));
                if ($apart <= self::WINDOW_DAYS) {
                    $candidates[] = [$apart, $row->onDay, $row->key, $renewal->key, $row, $renewal];
                }
            }
        }
        usort($candidates, static fn (array $one, array $other): int => array_slice($one, 0, 4) <=> array_slice($other, 0, 4));
        $pairs = [];
        $taken = [];
        foreach ($candidates as [, , $rowKey, $renewalKey, , $renewal]) {
            if (! isset($pairs[$rowKey]) && ! isset($taken[$renewalKey])) {
                $pairs[$rowKey] = $renewal;
                $taken[$renewalKey] = true;
            }
        }

        return $pairs;
    }

    /**
     * How a charge and its invoice differ, in the order of the cases.
     *
     * @param  ShadowChargeRow  $row  The charge.
     * @param  SourceRenewal  $renewal  The invoice.
     * @return list<ShadowChargeDifference>
     */
    private static function differencesOf(ShadowChargeRow $row, SourceRenewal $renewal): array
    {
        $differences = [];
        if (! self::same($row->beforeTax, $renewal->beforeTax)) {
            $differences[] = ShadowChargeDifference::Amount;
        }
        if (! self::same($row->tax, $renewal->tax)) {
            $differences[] = ShadowChargeDifference::Tax;
        }
        if ($row->onDay !== $renewal->raisedOn) {
            $differences[] = ShadowChargeDifference::Day;
        }

        return $differences;
    }

    /**
     * Whether two amounts are the same amount in the same currency.
     *
     * @param  Money  $one  An amount.
     * @param  Money  $other  The other.
     */
    private static function same(Money $one, Money $other): bool
    {
        return $one->amount === $other->amount && $one->currency === $other->currency;
    }

    /**
     * When the newest whole import run that wrote what it read, of any source, ended; null where the
     * newest finished run of each source read and wrote nothing, or none has finished.
     */
    private function judgedUntil(): ?\DateTimeImmutable
    {
        $latest = null;
        foreach ($this->runs->sources() as $source) {
            $run = $source->recordId === null ? null : $this->runs->latestEnded($source->recordId, true);
            if ($run !== null && ! $run->dryRun && $run->finishedAt !== null && ($latest === null || $run->finishedAt > $latest)) {
                $latest = $run->finishedAt;
            }
        }

        return $latest;
    }

    /**
     * For each payer of an invoice nothing expected, whether shadow billing leaves them out on a day: they
     * pay for a membership the source bills that a renewal hold holds that day.
     *
     * @param  list<SourceRenewal>  $renewals  The invoices nothing expected.
     * @return array<int, \Closure(string): bool> By the payer's row key.
     */
    private function leftOutPayers(array $renewals): array
    {
        $payers = array_values(array_unique(array_map(static fn (SourceRenewal $renewal): int => $renewal->payerKey, $renewals)));
        if ($payers === []) {
            return [];
        }
        $memberships = Membership::query()->where('billed_by', MembershipBiller::ImportSource->value)
            ->where(static fn (Builder $paidBy): Builder => $paidBy
                ->where(static fn (Builder $own): Builder => $own->whereNull('household_id')->whereIn('payer_person_id', $payers))
                ->orWhereIn('household_id', Household::query()->whereIn('payer_person_id', $payers)->select('id')))
            ->orderBy('id')->get();
        $byPayer = [];
        foreach ($memberships as $membership) {
            $byPayer[$this->dueItems->payerOf($membership)->id][] = $membership;
        }
        $leftOut = [];
        foreach ($byPayer as $payerKey => $held) {
            $leftOut[$payerKey] = fn (string $day): bool => array_filter($held, fn (Membership $membership): bool => $this->holds->reasonsFor($membership, $day) !== []) !== [];
        }

        return $leftOut;
    }

    /**
     * The days from one day to another: below nothing where the other is before.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $to  The other, `Y-m-d`.
     */
    private static function daysBetween(string $from, string $to): int
    {
        $start = new \DateTimeImmutable($from.' 12:00', new \DateTimeZone('UTC'));
        $end = new \DateTimeImmutable($to.' 12:00', new \DateTimeZone('UTC'));

        return (int) round(($end->getTimestamp() - $start->getTimestamp()) / 86400);
    }

    /**
     * An invoice's figures before any line is added: nothing of each, in its currency.
     *
     * @param  string  $currency  The invoice's currency.
     * @return array{total: Money, tax: Money, paid: Money}
     */
    private static function nothing(string $currency): array
    {
        return ['total' => new Money(0, $currency), 'tax' => new Money(0, $currency), 'paid' => new Money(0, $currency)];
    }
}
