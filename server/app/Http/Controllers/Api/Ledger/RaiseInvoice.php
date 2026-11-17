<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Ledger;

use App\Contracts\People\PersonRecords;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Http\Requests\Ledger\RaiseInvoiceRequest;
use App\Http\Resources\Ledger\LedgerInvoice;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PayerSight;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\Caller;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Refusal;

/**
 * Raise an invoice to a person by hand (docs/design.md PAY-19, PAY-13, INT-10): a fee, a materials fee or
 * a fee for not coming, for a stated reason, due on a day, blocking new registrations until paid where the
 * admin says so. Its lines are priced through the price quote before anything is written, so a tax or a
 * rule applies to a line raised by hand as to any other, and a quote that cannot be given raises nothing
 * (D103). The payer is told of it, by a notice that cannot be switched off. Charging it to the payer's
 * saved method is a second act of its own. It takes an `Idempotency-Key`, so a second press raises no
 * second invoice (API-4).
 *
 * Every line raised by hand carries an amount the admin types, so raising one is the treasurer's: its
 * permission sits at the money part's manage level, which the treasurer's role holds and the Membership and
 * Events roles do not (PAY-19). A caller without it is refused before the payer is looked up.
 *
 * A person not on file, one merged into another, and one whose name or money the caller may not be given
 * are each `unknownReference`, in the same words and before anything is priced or written, so the answer
 * tells nobody whether the id is a person's (R129, SEC-10).
 */
final readonly class RaiseInvoice
{
    /**
     * @param  Ledger  $ledger  Raises it.
     * @param  LedgerReader  $reader  Reads it back for the answer.
     * @param  PriceQuotes  $quotes  Prices its lines.
     * @param  PersonRecords  $people  The payer, and the admin.
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     * @param  PayerSight  $sight  Whether the caller may be given the payer.
     */
    public function __construct(
        private Ledger $ledger,
        private LedgerReader $reader,
        private PriceQuotes $quotes,
        private PersonRecords $people,
        private MembershipDays $days,
        private PayerSight $sight,
    ) {}

    /**
     * Raise it.
     *
     * @param  RaiseInvoiceRequest  $request  The payer, the lines, the reason, the due day and the block.
     * @return LedgerInvoice|Refusal A refusal with code `unknownReference` for a payer not on file or
     *                               one the caller may not be given,
     *                               `priceUnavailable` where the lines cannot be priced now, or
     *                               `currencyRefused` for a line in another currency than the
     *                               organization's.
     */
    public function __invoke(RaiseInvoiceRequest $request): LedgerInvoice|Refusal
    {
        $caller = Caller::of($request);
        $payer = $this->people->find($request->personId());
        if ($payer === null || ! $this->sight->shows($caller, $payer->publicId())) {
            return new Refusal(RefusalCode::UnknownReference, 'That person was not found.', 'personId names no person.', ['personId' => 'No such person.']);
        }
        $callerId = $caller->personId;
        $items = array_map(static fn (array $line): DueItem => new DueItem($line['type'], $payer->public_id, $line['words'], $line['amount']), $request->lines());
        $today = $this->days->today();
        $priced = $this->quotes->quote(new PriceRequest($items, $today, $payer->public_id));
        if ($priced instanceof Refusal) {
            return $priced->code === RefusalCode::CodeRefused
                ? new Refusal(RefusalCode::PriceUnavailable, 'The price cannot be worked out now, so no invoice is created.', 'The price quote refused the lines.')
                : $priced;
        }
        $invoice = $this->ledger->raise(new NewInvoice(
            payer: $payer,
            type: LedgerInvoiceType::ByHand,
            lines: $priced,
            dueOn: $request->dueOn() ?? $today,
            blocksRegistrations: $request->blocksRegistrations(),
            reason: $request->reason(),
            raisedBy: $callerId === null ? null : $this->people->find($callerId->value),
        ));
        if ($invoice instanceof Refusal) {
            // A payer merged away while the invoice was raised is answered as one not on file.
            return $invoice->code === RefusalCode::NotFound
                ? new Refusal(RefusalCode::UnknownReference, 'That person was not found.', 'personId names no person.', ['personId' => 'No such person.'])
                : $invoice;
        }

        return LedgerInvoice::of($this->reader->view($invoice));
    }
}
