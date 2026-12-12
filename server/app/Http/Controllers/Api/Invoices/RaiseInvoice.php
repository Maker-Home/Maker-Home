<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Invoices;

use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Http\Middleware\ResolveInputIds;
use App\Http\Requests\Invoices\RaiseInvoiceRequest;
use App\Http\Resources\Ledger\LedgerInvoice;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PayerVisibility;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\CreditFirstCharges;
use App\Support\Api\Caller;
use App\Support\Api\InputRecords;
use App\Support\Api\StandardRefusals;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Refusal;

/**
 * Raise an invoice to a person by hand (docs/design.md PAY-19, PAY-13, INT-10): a fee or a materials fee,
 * for a stated reason, due on a day. Its lines are priced through the price quote before anything is written, so a tax or a
 * rule applies to a line raised by hand as to any other, and a quote that cannot be given raises nothing
 * (D103). The payer is told of it, by a notice that cannot be switched off. Charging it to the payer's
 * saved method is a second act of its own. It takes an `Idempotency-Key`, so a second press raises no
 * second invoice (API-4).
 *
 * Every line raised by hand carries an amount the admin types, so raising one is the treasurer's: its
 * permission, `money.invoice.create`, is one the treasurer's role holds and the Membership and
 * Events roles do not (PAY-19). A caller without it is refused before the payer is looked up.
 *
 * A person not on file, one merged into another, one the caller does not reach and one whose money the caller
 * may not be given are each `unknownReference`, in the same words and before anything is priced or written, so the answer
 * tells nobody whether the id is a person's (R129, SEC-10).
 *
 * An integration key given the permission raises one too, and the invoice records the key as who raised it (API-22). Until the migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class RaiseInvoice
{
    /**
     * @param  Ledger  $ledger  Raises it.
     * @param  LedgerReader  $reader  Reads it back for the answer.
     * @param  PriceQuotes  $quotes  Prices its lines.
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     * @param  PayerVisibility  $visibility  Whether the caller may be given the payer's money.
     * @param  ActedByCaller  $actors  Who raises it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the record keeps the key yet.
     * @param  CreditFirstCharges  $credits  What of the payer's credit would come off paying it now, for the answer.
     */
    public function __construct(
        private Ledger $ledger,
        private LedgerReader $reader,
        private PriceQuotes $quotes,
        private MembershipDays $days,
        private PayerVisibility $visibility,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private CreditFirstCharges $credits,
    ) {}

    /**
     * Raise it.
     *
     * @param  RaiseInvoiceRequest  $request  The payer, the lines, the reason and the due day.
     * @return LedgerInvoice|Refusal A refusal: `unavailable` for a key while the update that keeps it has not run; or one with code `unknownReference` for a payer not on file or
     *                               one the caller may not be given,
     *                               `priceUnavailable` where the lines cannot be priced now, or
     *                               `currencyRefused` for a line in another currency than the
     *                               organization's.
     */
    public function __invoke(RaiseInvoiceRequest $request): LedgerInvoice|Refusal
    {
        $caller = Caller::of($request);
        // The step that resolves the input's ids found the payer and judged that the caller reaches them.
        $payer = InputRecords::of($request)->one('personId', Person::class);
        if ($payer === null || ! $this->visibility->shows($caller, $payer->publicId())) {
            return ResolveInputIds::unknown('personId');
        }
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'raise invoices', ['invoices.raised_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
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
            reason: $request->reason(),
            raisedBy: $by->person,
            raisedByKey: $by->key,
        ));
        if ($invoice instanceof Refusal) {
            // A payer merged away while the invoice was raised is answered as one not on file.
            return $invoice->code === RefusalCode::NotFound
                ? new Refusal(RefusalCode::UnknownReference, 'That person was not found.', 'personId names no person.', ['personId' => 'No such person.'])
                : $invoice;
        }

        $view = $this->reader->view($invoice);

        return LedgerInvoice::of($view, $this->credits->ofInvoice($view));
    }
}
