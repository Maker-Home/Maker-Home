<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Checkouts;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\RecordReach;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Checkouts\CheckoutMethodSaving;
use App\Enums\Checkouts\CheckoutPurpose;
use App\Enums\Payments\PaymentPluginUse;
use App\Http\Requests\Checkouts\StartCheckoutRequest;
use App\Http\Resources\Checkouts\CheckoutsStarted;
use App\Models\Ledger\Invoice;
use App\Services\Checkouts\CheckoutCallers;
use App\Services\Checkouts\Checkouts;
use App\Services\Checkouts\PaymentPluginOffers;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\PaymentMethods;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Checkouts\CheckoutBeginning;
use App\Support\Ledger\InvoiceView;
use App\Support\Ledger\LedgerReferences;
use App\Support\Refusal;

/**
 * Start a checkout of invoices through a payment plugin (docs/design.md PAY-2, PAY-24, PAY-25, D130,
 * SEC-12; decisions 23 and 24 of the plan): the checkout is begun at the plugin, and the answer is how it
 * is shown and its secret, given this once, with which the client completes it, reads it and tries it
 * again. Nothing is charged until it is completed. It is begun only at a plugin the payment settings offer
 * for what it pays (PAY-4): for a caller who pays for someone else, an admin or an integration key, the
 * column of what an admin may charge to; otherwise, for one that saves the method or pays a line with a
 * term, the recurring column, and for any other the column of single payments.
 *
 * Each invoice named is asked of the permission function, and one the caller may not be given is
 * answered as an unknown reference, as one that does not exist: the payer pays their own, a pay link's
 * token pays its case's, and an admin pays one for its payer, recorded under the admin. They are all of
 * one payer. A signed-in payer paying their own invoice is never challenged or paused by the checkout
 * guard; every other start is asked. Where the method entered is saved, a pay link's token saves it in
 * place of the saved one with no reauthentication (D130); any other caller saves it only for a payer with none, and
 * is refused `methodAlreadySaved` otherwise, to replace it with replacePaymentMethod and its reauthentication. How
 * the caller reaches the invoice is the permission function's own answer, never read from the token.
 * It is refused without an `Idempotency-Key`.
 *
 * An integration key given the permission starts a checkout of any invoice as an admin does, and the
 * checkout, and the charge its completion orders, record the key as who started it (API-22). Until the
 * migrations that keep the key have run, a key is refused as unavailable.
 */
final readonly class StartCheckout
{
    /**
     * @param  Checkouts  $checkouts  Begins it.
     * @param  CheckoutCallers  $callers  The caller and the guard's attempt.
     * @param  PaymentPluginOffers  $offers  The plugins offered for what it pays.
     * @param  LedgerReader  $ledger  The invoices and their payer.
     * @param  PermissionAnswer  $permissions  Whether the caller may pay each invoice.
     * @param  RecordReach  $reach  How the caller reaches them.
     * @param  PaymentMethods  $methods  Whether the payer has a saved method.
     * @param  KeyColumns  $keyColumns  Whether the checkout and its charge keep the key yet.
     */
    public function __construct(
        private Checkouts $checkouts,
        private CheckoutCallers $callers,
        private PaymentPluginOffers $offers,
        private LedgerReader $ledger,
        private PermissionAnswer $permissions,
        private RecordReach $reach,
        private PaymentMethods $methods,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Start it.
     *
     * @param  StartCheckoutRequest  $request  What to pay, and how.
     * @return CheckoutsStarted|Refusal A refusal with code `unknownReference` for an invoice that is not on
     *                                  file or that the caller may not pay; `malformed` for invoices of
     *                                  more than one payer; `pluginNotOffered` for a plugin not offered for
     *                                  what it pays;
     *                                  `methodAlreadySaved` for a method to save beside the saved one;
     *                                  `secondFactorNeeded` where only an admin's powers are not live;
     *                                  `unavailable` for a key while the update that keeps it has not run;
     *                                  and each refusal of beginning a checkout.
     */
    public function __invoke(StartCheckoutRequest $request): CheckoutsStarted|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->callers->actorOf($request);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'start checkouts', ['checkouts.started_by_integration_key_id', 'charges.ordered_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $invoices = [];
        foreach ($request->invoiceIds() as $id) {
            $invoice = $this->ledger->invoice($id);
            if ($invoice === null) {
                return self::unknown();
            }
            $may = $this->permissions->forRecord($caller, [Permission::MoneyCheckoutCreate, Permission::MoneyCheckoutMineCreate], $invoice);
            if ($may instanceof Refusal) {
                return $may->code === RefusalCode::SecondFactorNeeded ? $may : self::unknown();
            }
            $invoices[] = $invoice;
        }
        // Who pays is read from an invoice that still owes: one that money paid belongs to whoever paid it,
        // who need not be who owes the others now (MEM-2).
        $views = array_values(array_filter(array_map($this->ledger->view(...), $invoices), static fn (InvoiceView $view): bool => $view->owed() > 0));
        if ($views === []) {
            return new Refusal(RefusalCode::NothingOwed, 'Nothing is owed on this, so there is nothing to pay.', 'Every line of the invoices owes nothing.');
        }
        $payer = $views[0]->payer;
        foreach ($invoices as $invoice) {
            if ($invoice->presentPayerKey() !== $payer->id) {
                return StandardRefusals::malformed(['invoiceIds' => 'The invoices of one checkout are all of one payer.']);
            }
        }
        $reached = $this->reach->reachedThrough($caller, [Permission::MoneyCheckoutCreate, Permission::MoneyCheckoutMineCreate], $invoices[0]);
        $own = in_array(Relationship::Own, $reached, true);
        $lines = [];
        foreach ($invoices as $invoice) {
            array_push($lines, ...$this->ledger->linesOf($invoice));
        }
        // A caller who reaches the payer through no relationship pays for someone else (PAY-4).
        $use = PaymentPluginUse::forCheckout($reached === [], $request->saveMethod(), $lines);
        $plugin = $this->offers->offeredFor($request->pluginId(), $use);
        if ($plugin instanceof Refusal) {
            return $plugin;
        }
        $saving = CheckoutMethodSaving::None;
        if ($request->saveMethod()) {
            $throughLink = ! $own && in_array(Relationship::ScopeSubject, $reached, true);
            if (! $throughLink && $this->methods->savedFor($payer) !== null) {
                return new Refusal(RefusalCode::MethodAlreadySaved, 'A payment method is saved already. Replace it instead.', 'The payer has a saved method: replace it with replacePaymentMethod, which asks a reauthentication (PAY-46).');
            }
            $saving = $throughLink ? CheckoutMethodSaving::Replace : CheckoutMethodSaving::Save;
        }
        $started = $this->checkouts->begin(new CheckoutBeginning(
            $payer,
            $invoices,
            $plugin,
            $use,
            CheckoutPurpose::Invoices,
            $saving,
            self::descriptionOf($invoices),
            $request->returnAddress(),
            $request->cancelAddress(),
            $request->returnState(),
            $this->callers->attemptOf($request, $own ? $payer : null),
            $request->challengeAnswer(),
            $by,
            $by->person !== null && $by->person->id !== $payer->id && ! $own ? $by->person : null,
        ));

        return $started instanceof Refusal ? $started : CheckoutsStarted::of($started);
    }

    /**
     * What the payer's statement may say of the invoices: their references.
     *
     * @param  list<Invoice>  $invoices  The invoices.
     */
    private static function descriptionOf(array $invoices): string
    {
        $references = array_map(static fn (Invoice $invoice): string => LedgerReferences::of($invoice->public_id), $invoices);

        return (count($references) === 1 ? 'Invoice ' : 'Invoices ').implode(', ', $references);
    }

    /**
     * The refusal of an invoice that is not on file or that the caller may not pay, which are one answer.
     */
    private static function unknown(): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, 'That invoice was not found.', 'An invoice named is not on file, or is not one the caller may pay.', ['invoiceIds' => 'This names an invoice that was not found.']);
    }
}
