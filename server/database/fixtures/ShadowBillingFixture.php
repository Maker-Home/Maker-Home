<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\ActorContext;
use App\Contracts\Memberships\MembershipRepository;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Audit\Actor;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewMembership;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;

/**
 * What shadow billing compares, for tests and for sample data (docs/design.md MIG-15): memberships the
 * import source bills, with the spans the source says were paid, and the renewal invoices the source
 * raised, each written as an import run writes it, through the memberships part and the ledger, never by
 * writing rows. Each write that only an import may make is made as the import; the rest as whoever the
 * caller sets as acting.
 */
final readonly class ShadowBillingFixture
{
    /**
     * @param  MembershipRepository  $memberships  Opens memberships and records their spans.
     * @param  Ledger  $ledger  Writes what the source raised and what was paid of it.
     * @param  LedgerReader  $reader  The organization's currency and an invoice's lines.
     * @param  ActorContext  $actors  Acts as the import for its own writes.
     * @param  MembershipDays  $days  The moment of a day.
     * @param  PublicIdGenerator  $ids  Each brought record's reference at the source.
     */
    public function __construct(
        private MembershipRepository $memberships,
        private Ledger $ledger,
        private LedgerReader $reader,
        private ActorContext $actors,
        private MembershipDays $days,
        private PublicIdGenerator $ids,
    ) {}

    /**
     * A membership the import source bills, with one span paid there.
     *
     * @param  Person  $holder  Who holds it and pays.
     * @param  Plan  $plan  The plan.
     * @param  string  $startsOn  The span's first day, `Y-m-d`.
     * @param  string  $paidThrough  Its last day, `Y-m-d`.
     *
     * @throws \LogicException When the memberships part refuses it.
     */
    public function sourceMembership(Person $holder, Plan $plan, string $startsOn, string $paidThrough): Membership
    {
        $membership = $this->asImport(fn (): Membership|Refusal => $this->memberships->create(new NewMembership($holder, $plan, billedBy: MembershipBiller::ImportSource)));
        if ($membership instanceof Refusal) {
            throw new \LogicException("The sample membership was refused: {$membership->devMessage}");
        }
        $this->renewedAtSource($membership, $startsOn, $paidThrough);

        return $membership;
    }

    /**
     * A span the source says was paid, as a renewal there records it.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $startsOn  The span's first day, `Y-m-d`.
     * @param  string  $paidThrough  Its last day, `Y-m-d`.
     *
     * @throws \LogicException When the memberships part refuses it.
     */
    public function renewedAtSource(Membership $membership, string $startsOn, string $paidThrough): MembershipPeriod
    {
        $period = $this->asImport(fn (): MembershipPeriod|Refusal => $this->memberships->recordPeriod($membership, $startsOn, $paidThrough, MembershipWriter::Import));
        if ($period instanceof Refusal) {
            throw new \LogicException("The sample span was refused: {$period->devMessage}");
        }

        return $period;
    }

    /**
     * A renewal invoice the source raised, as an import brings it, paid there or not. Its line is for its
     * payer, as the import names a line it brings.
     *
     * @param  Person  $payer  Who pays it.
     * @param  string  $raisedOn  The day the source raised it, `Y-m-d`.
     * @param  int  $beforeTax  Its price before tax, in minor units.
     * @param  list<array{0: string, 1: int, 2: int}>  $taxes  Its taxes: each its name, its rate in millionths and its amount.
     * @param  bool  $paid  Whether it was paid in full at the source.
     *
     * @throws \LogicException When the ledger refuses it.
     */
    public function sourceRenewal(Person $payer, string $raisedOn, int $beforeTax, array $taxes = [], bool $paid = false): Invoice
    {
        $line = new PricedLine(
            new DueItem(InvoiceLineType::MembershipTerm, $payer->public_id, 'Membership renewal', $this->money($beforeTax)),
            [],
            array_map(fn (array $tax): LineTax => new LineTax($tax[0], $tax[1], $this->money($tax[2])), $taxes),
        );
        $raisedAt = $this->days->momentOf($raisedOn)->setTime(9, 0);
        $invoice = $this->asImport(fn (): Invoice|Refusal => $this->ledger->bringInvoice(new NewInvoice($payer, LedgerInvoiceType::Renewal, [$line], $raisedOn, originKey: 'sample-source-invoice:'.$this->ids->next()->value, raisedAt: $raisedAt)));
        if ($invoice instanceof Refusal) {
            throw new \LogicException("The sample invoice was refused: {$invoice->devMessage}");
        }
        if ($paid) {
            $payment = $this->asImport(fn (): Payment|Refusal => $this->ledger->bringPayment(new NewPayment(
                $payer,
                $this->money($line->total()->amount),
                LedgerPaymentMethod::Plugin,
                'sample-source-payment:'.$this->ids->next()->value,
                $raisedOn,
                array_values(array_filter($this->reader->linesOf($invoice), static fn (InvoiceLine $one): bool => $one->amount > 0)),
            )));
            if ($payment instanceof Refusal) {
                throw new \LogicException("The sample payment was refused: {$payment->devMessage}");
            }
        }

        return $invoice;
    }

    /**
     * Do a write as an import run does it.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The write.
     * @return TResult
     */
    private function asImport(\Closure $work): mixed
    {
        return $this->actors->actingAs(new Actor(origin: ActorOrigin::Import, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'import'), $work);
    }

    /**
     * An amount in the organization's currency.
     *
     * @param  int  $amount  In minor units.
     */
    private function money(int $amount): Money
    {
        return new Money($amount, $this->reader->currency());
    }
}
