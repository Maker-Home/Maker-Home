<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\Payments\CheckoutAttempt;
use App\Enums\Checkouts\CheckoutMethodSaving;
use App\Enums\Checkouts\CheckoutPurpose;
use App\Enums\Payments\PaymentPluginUse;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;
use App\Services\Checkouts\Checkouts;
use App\Services\Ledger\LedgerReader;
use App\Support\ActedBy;
use App\Support\Checkouts\CheckoutBeginning;
use App\Support\Checkouts\CheckoutView;
use App\Support\Checkouts\StartedCheckout;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\LedgerReferences;
use App\Support\Refusal;

/**
 * Checkouts for tests and for sample data (docs/codingStandards.md, Tests), begun and completed through
 * the checkouts part's own service as its operations begin and complete them, never by writing rows. The
 * payer is signed in, so the checkout guard neither challenges nor pauses them; the caller sets who is
 * acting.
 */
final readonly class CheckoutFixture
{
    /** The address a sample checkout is started from. */
    public const string ADDRESS = '192.0.2.10';

    /**
     * @param  Checkouts  $checkouts  Begins and completes them.
     * @param  LedgerReader  $ledger  An invoice's payer.
     */
    public function __construct(
        private Checkouts $checkouts,
        private LedgerReader $ledger,
    ) {}

    /**
     * A checkout of an invoice, begun at a plugin by its payer, signed in.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  CheckoutMethodSaving  $saving  What it does with the method entered.
     * @param  ?array{0: string, 1: string, 2: string}  $redirect  A redirect's return address, cancel address and state; null for none.
     *
     * @throws \LogicException When it is refused.
     */
    public function invoiceCheckout(Invoice $invoice, InstalledPlugin $plugin, CheckoutMethodSaving $saving = CheckoutMethodSaving::None, ?array $redirect = null): StartedCheckout
    {
        $payer = $this->ledger->view($invoice)->payer;

        return $this->begun(new CheckoutBeginning(
            $payer,
            [$invoice],
            $plugin,
            PaymentPluginUse::forCheckout(false, $saving->saves(), $this->ledger->linesOf($invoice)),
            CheckoutPurpose::Invoices,
            $saving,
            'Invoice '.LedgerReferences::of($invoice->public_id),
            $redirect[0] ?? null,
            $redirect[1] ?? null,
            $redirect[2] ?? null,
            new CheckoutAttempt(self::ADDRESS, null, null, null, $payer->public_id),
            null,
            ActedBy::person($payer),
        ));
    }

    /**
     * A checkout that only saves a method for a person, begun by them, signed in.
     *
     * @param  Person  $person  Whose method it is.
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  CheckoutMethodSaving  $saving  Saved where none is, or in place of the saved one.
     *
     * @throws \LogicException When it is refused.
     */
    public function methodCheckout(Person $person, InstalledPlugin $plugin, CheckoutMethodSaving $saving = CheckoutMethodSaving::Save): StartedCheckout
    {
        return $this->begun(new CheckoutBeginning(
            $person,
            [],
            $plugin,
            PaymentPluginUse::RecurringCharges,
            CheckoutPurpose::SavedMethod,
            $saving,
            Checkouts::SAVING_DESCRIPTION,
            null,
            null,
            null,
            new CheckoutAttempt(self::ADDRESS, null, null, null, $person->public_id),
            null,
            ActedBy::person($person),
        ));
    }

    /**
     * Complete a checkout with what the payer's entry gave.
     *
     * @param  StartedCheckout  $started  The checkout.
     * @param  array<string, mixed>  $entry  What the payer's entry gave.
     *
     * @throws \LogicException When it is refused.
     */
    public function completed(StartedCheckout $started, array $entry): CheckoutView
    {
        $view = $this->checkouts->complete($started->view->checkout, $entry);
        if ($view instanceof Refusal) {
            throw new \LogicException("The sample checkout's completion was refused: {$view->devMessage}");
        }

        return $view;
    }

    /**
     * Begin a checkout, stopping at a refusal.
     *
     * @param  CheckoutBeginning  $beginning  What to begin.
     *
     * @throws \LogicException When it is refused.
     */
    private function begun(CheckoutBeginning $beginning): StartedCheckout
    {
        $started = $this->checkouts->begin($beginning);
        if ($started instanceof Refusal) {
            throw new \LogicException("The sample checkout was refused: {$started->devMessage}");
        }

        return $started;
    }
}
