<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\Capabilities\PaymentSavedMethod;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\Charger;
use App\Services\Payments\PaymentMethods;
use App\Support\Integrations\InstalledProvider;
use App\Support\Payments\ChargeOrder;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * Saved payment methods and charges for tests and for sample data (docs/codingStandards.md, Tests),
 * written through the payments part's own services as a checkout or an operation would write them, never
 * by writing rows. A method's token is one its provider gave, through its own checkout; the caller sets
 * who is acting.
 */
final readonly class PaymentsFixture
{
    /**
     * @param  PaymentMethods  $methods  Saves the methods.
     * @param  Charger  $charger  Orders the charges.
     * @param  LedgerReader  $ledger  The invoices' lines.
     * @param  ConnectionInterface  $database  The transaction a charge is ordered in.
     */
    public function __construct(
        private PaymentMethods $methods,
        private Charger $charger,
        private LedgerReader $ledger,
        private ConnectionInterface $database,
    ) {}

    /**
     * A person's saved method, saved as the one their renewals are charged to; one already saved is
     * replaced.
     *
     * @param  Person  $person  Whose it is.
     * @param  InstalledProvider  $provider  The provider that gave it.
     * @param  PaymentSavedMethod  $saved  Its token and hints, as the provider gave them.
     *
     * @throws \LogicException When it is refused.
     */
    public function savedMethod(Person $person, InstalledProvider $provider, #[\SensitiveParameter] PaymentSavedMethod $saved): PaymentMethod
    {
        $method = $this->methods->replace($person, $provider, $saved);
        if ($method instanceof Refusal) {
            throw new \LogicException("The sample method was refused: {$method->devMessage}");
        }

        return $method;
    }

    /**
     * A charge of an invoice's lines that charge something to its payer's saved method, ordered as an
     * operation orders one, and not yet carried out.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  bool  $payerPresent  Whether the payer was there.
     * @param  ?string  $originKey  What made it, for an order made again; null for none.
     *
     * @throws \LogicException When it is refused.
     */
    public function charge(Invoice $invoice, bool $payerPresent = false, ?string $originKey = null): Charge
    {
        $payer = $this->ledger->view($invoice)->payer;
        $lines = array_values(array_filter($this->ledger->linesOf($invoice), static fn (InvoiceLine $line): bool => $line->amount > 0));
        $charge = $this->database->transaction(fn (): Charge|Refusal => $this->charger->chargeSavedMethod(new ChargeOrder($payer, $lines, PaymentsChargeOrigin::Renewal, 'Sample charge', $payerPresent, $originKey)));
        if ($charge instanceof Refusal) {
            throw new \LogicException("The sample charge was refused: {$charge->devMessage}");
        }

        return $charge;
    }
}
