<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Ledger;

use App\Contracts\People\PersonRecords;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\LedgerInvoiceKind;
use App\Http\Requests\Ledger\RaiseInvoiceRequest;
use App\Http\Resources\Ledger\LedgerInvoice;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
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
 * A person not on file, or one merged into another, is `unknownReference`.
 */
final readonly class RaiseInvoice
{
    /**
     * @param  Ledger  $ledger  Raises it.
     * @param  LedgerReader  $reader  Reads it back for the answer.
     * @param  PriceQuotes  $quotes  Prices its lines.
     * @param  PersonRecords  $people  The payer, and the admin.
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     */
    public function __construct(
        private Ledger $ledger,
        private LedgerReader $reader,
        private PriceQuotes $quotes,
        private PersonRecords $people,
        private MembershipDays $days,
    ) {}

    /**
     * Raise it.
     *
     * @param  RaiseInvoiceRequest  $request  The payer, the lines, the reason, the due day and the block.
     * @return LedgerInvoice|Refusal A refusal with code `unknownReference` for a payer not on file,
     *                               `priceUnavailable` where the lines cannot be priced now, or
     *                               `currencyRefused` for a line in another currency than the
     *                               organization's.
     */
    public function __invoke(RaiseInvoiceRequest $request): LedgerInvoice|Refusal
    {
        $payer = $this->people->find($request->personId());
        if ($payer === null) {
            return new Refusal(RefusalCode::UnknownReference, 'That person is not on file.', 'personId names no person.', ['personId' => 'No such person.']);
        }
        $callerId = Caller::of($request)->personId;
        $items = array_map(static fn (array $line): DueItem => new DueItem($line['kind'], $payer->public_id, $line['words'], $line['amount']), $request->lines());
        $today = $this->days->today();
        $priced = $this->quotes->quote(new PriceRequest($items, $today, $payer->public_id));
        if ($priced instanceof Refusal) {
            return $priced->code === RefusalCode::CodeRefused
                ? new Refusal(RefusalCode::PriceUnavailable, 'The price cannot be worked out now, so nothing is raised.', 'The price quote refused the lines.')
                : $priced;
        }
        $invoice = $this->ledger->raise(new NewInvoice(
            payer: $payer,
            kind: LedgerInvoiceKind::ByHand,
            lines: $priced,
            dueOn: $request->dueOn() ?? $today,
            blocksRegistrations: $request->blocksRegistrations(),
            reason: $request->reason(),
            raisedBy: $callerId === null ? null : $this->people->find($callerId->value),
        ));
        if ($invoice instanceof Refusal) {
            return $invoice;
        }

        return LedgerInvoice::of($this->reader->view($invoice));
    }
}
