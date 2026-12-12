<?php

declare(strict_types=1);

namespace App\Services\Checkouts;

use App\Contracts\Capabilities\PaymentCheckout;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Payments\CheckoutAttempt;
use App\Contracts\Payments\CheckoutGuard;
use App\Contracts\RandomSource;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Checkouts\CheckoutPurpose;
use App\Enums\Checkouts\CheckoutsState;
use App\Enums\Payments\PaymentPluginUse;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Jobs\Checkouts\CompleteMethodCheckout;
use App\Models\Checkouts\Checkout;
use App\Models\Checkouts\CheckoutLine;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Billing\EndedTerms;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Integrations\GuardedPaymentPlugin;
use App\Services\Integrations\PluginRecords;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\Charger;
use App\Services\Payments\PaymentMethods;
use App\Services\Purchases\PurchaseCredits;
use App\Services\Purchases\PurchasePrices;
use App\Services\Purchases\Purchases;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Checkouts\CheckoutBeginning;
use App\Support\Checkouts\CheckoutView;
use App\Support\Checkouts\StartedCheckout;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\Payments\EntryChargeOrder;
use App\Support\Payments\PaymentsQueue;
use App\Support\Payments\PurchaseChargeOrder;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\Purchases\PurchaseTypes;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Checkouts (docs/design.md PAY-2, PAY-4, PAY-9, PAY-24, PAY-25, SEC-12, section 8.2; decisions 23 and
 * 24 of the plan): a checkout is begun at a payment plugin, completed with what the payer's entry gave,
 * read until it is settled, and tried again after a decline.
 *
 * Beginning one asks the checkout guard first, and refuses, before the plugin is asked, a redirect whose
 * addresses no registered client holds exactly, an invoice in another currency than the organization
 * charges in, a line billed elsewhere or of an invoice an import brought that its source still bills, and
 * invoices that owe nothing. It makes the id of the charge it will order and begins the checkout at the
 * plugin under it, inside the caller's transaction, before anything is written: the one call to a payment
 * company an operation waits on (decision 23), which moves no money, and a checkout begun there whose
 * transaction rolls back runs out there by itself. It then writes the checkout with the part of each line
 * it pays, and the fingerprint of a secret of at least 128 random bits, which is answered once.
 *
 * Completing one asks {@see PaymentCheckoutCompletion::refusalOfEntry()} of the entry before anything is
 * recorded, orders the charge under the checkout's reference through {@see Charger::chargeEntry()}, which
 * keeps every guard of a charge, and keeps the entry for the worker ({@see CheckoutEntries}); one that
 * only saves a method pushes its own worker's job. A checkout completed already answers as it stands, so
 * completing twice charges once. A checkout that failed is begun again at the plugin under a new
 * reference, after the guard is asked again, and keeps its secret.
 *
 * Where a checkout stands is derived ({@see stateOf()}), never stored. Each of its writes is in the
 * caller's transaction, or one of its own.
 */
final readonly class Checkouts
{
    /** How many random bytes a checkout's secret has: 256 bits. */
    public const int SECRET_BYTES = 32;

    /** The description of a checkout that only saves a method. */
    public const string SAVING_DESCRIPTION = 'Saving a payment method';

    /**
     * @param  ConnectionResolverInterface  $connections  The writes. Its default connection is asked at each call.
     * @param  CheckoutGuard  $guard  Whether a checkout may start.
     * @param  PluginRegistry  $registry  Hands out the plugin, guarded.
     * @param  LedgerReader  $ledger  What each line owes, and the currency.
     * @param  Charger  $charger  Orders the charge a completion makes, and whether a line is billed elsewhere.
     * @param  EndedTerms  $endedTerms  Whether what a line still owed on is for has ended, asked as one begins.
     * @param  CheckoutEntries  $entries  Keeps the payer's entry for the worker.
     * @param  CheckoutReturnAddresses  $returns  The check of a redirect's addresses.
     * @param  PaymentMethods  $methods  The plugin a record names.
     * @param  PublicIdGenerator  $ids  The id of the charge a checkout orders.
     * @param  RandomSource  $random  The secret.
     * @param  Dispatcher  $jobs  Pushes the completion of a checkout that only saves a method.
     * @param  PaymentsQueue  $queue  The queue it goes on.
     * @param  Purchases  $purchases  The purchase a checkout pays, and whether it may be paid now.
     * @param  PurchaseTypes  $purchaseTypes  The locks of a purchase's type, taken before it is charged.
     * @param  PurchasePrices  $purchasePrices  Claims the use of the discount code kept with a purchase as its charge is ordered.
     * @param  PurchaseCredits  $purchaseCredits  What a checkout of a purchase is for: its total less the credit it holds.
     * @param  KeyColumns  $keyColumns  Writes who started a checkout, the integration key's column once it is there.
     * @param  PaymentPluginOffers  $offers  Whether a retry's plugin is still offered for what it pays.
     * @param  IntegrationKeyService  $keys  The integration key that started a checkout, which its charge names.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     * @param  PluginRecords  $pluginRecords  Holds the checkout's plugin on while a completion is made.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CheckoutGuard $guard,
        private PluginRegistry $registry,
        private LedgerReader $ledger,
        private Charger $charger,
        private EndedTerms $endedTerms,
        private CheckoutEntries $entries,
        private CheckoutReturnAddresses $returns,
        private PaymentMethods $methods,
        private PublicIdGenerator $ids,
        private RandomSource $random,
        private Dispatcher $jobs,
        private PaymentsQueue $queue,
        private Purchases $purchases,
        private PurchaseTypes $purchaseTypes,
        private PurchasePrices $purchasePrices,
        private PurchaseCredits $purchaseCredits,
        private KeyColumns $keyColumns,
        private PaymentPluginOffers $offers,
        private IntegrationKeyService $keys,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private PluginRecords $pluginRecords,
    ) {}

    /**
     * The fingerprint a checkout's secret is kept as.
     *
     * @param  string  $secret  The secret.
     */
    public static function fingerprint(#[\SensitiveParameter] string $secret): string
    {
        return hash('sha256', 'checkoutSecret:'.$secret);
    }

    /**
     * A checkout by its public id; null for none.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?Checkout
    {
        return preg_match('/^[0-9A-Za-z]{22}$/', $publicId) === 1 ? Checkout::query()->where('public_id', $publicId)->first() : null;
    }

    /**
     * Whether a secret is a checkout's own: its id alone is no credential (decision 24).
     *
     * @param  Checkout  $checkout  The checkout.
     * @param  string  $secret  The secret sent.
     */
    public function holdsSecret(Checkout $checkout, #[\SensitiveParameter] string $secret): bool
    {
        return hash_equals($checkout->secret_fingerprint, self::fingerprint($secret));
    }

    /**
     * Begin a checkout at its plugin and write it.
     *
     * @param  CheckoutBeginning  $beginning  What to begin.
     * @return StartedCheckout|Refusal A refusal with code `returnAddressRefused` for an address to come
     *                                 back to, given for a plugin of either type, that no registered client
     *                                 holds exactly; `challengeNeeded` or
     *                                 `checkoutPaused` from the checkout guard; `currencyRefused` for an
     *                                 invoice in another currency; `inChargeElsewhere` for a line billed
     *                                 elsewhere, or of an invoice an import brought that its source still
     *                                 bills; `nothingOwed` where the invoices owe nothing; `termEnded` where
     *                                 what a line still owed on is for has ended; `pluginNotOffered`
     *                                 where the plugin is off or does not fit, or saves no method and one is
     *                                 to be saved; `invalidArgument` for a redirect the plugin was given no way back
     *                                 from; `unavailable` when the plugin cannot begin one now.
     */
    public function begin(CheckoutBeginning $beginning): StartedCheckout|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($beginning): StartedCheckout|Refusal {
            if ($beginning->returnAddress !== null && $beginning->cancelAddress !== null) {
                $addresses = $this->returns->refusalOf($beginning->returnAddress, $beginning->cancelAddress);
                if ($addresses !== null) {
                    return $addresses;
                }
            }
            $parts = $beginning->purpose === CheckoutPurpose::Invoices ? $this->partsOf($beginning) : [];
            if ($parts instanceof Refusal) {
                return $parts;
            }
            if ($beginning->methodSaving->saves() && ! PaymentPluginOffers::savesMethod($beginning->plugin)) {
                return new Refusal(RefusalCode::PluginNotOffered, 'This way to pay does not save a payment method.', 'The plugin charges no saved method, so it saves none (PAY-9).');
            }
            $payments = $this->handed($beginning->plugin);
            if ($payments instanceof Refusal) {
                return $payments;
            }
            $allowed = $this->guard->checkStart($beginning->attempt, $beginning->challengeAnswer);
            if ($allowed instanceof Refusal) {
                return $allowed;
            }
            $reference = $this->ids->next()->value;
            // A purchase's checkout is for what is due: its total less the credit of its buyer it holds (PAY-32).
            $amount = $beginning->purchase !== null ? new Money($this->purchaseCredits->due($beginning->purchase), $beginning->purchase->currency) : new Money(array_sum(array_map(static fn (array $part): int => $part[1], $parts)), $this->ledger->currency());
            $start = $this->beginAt($payments, $reference, $amount, $beginning->methodSaving->saves(), $beginning->description, $beginning->returnAddress, $beginning->cancelAddress, $beginning->state);
            if ($start instanceof Refusal) {
                return $start;
            }
            $secret = rtrim(strtr(base64_encode($this->random->bytes(self::SECRET_BYTES)), '+/', '-_'), '=');
            $checkout = new Checkout([
                'person_id' => $beginning->payer?->id,
                'purchase_id' => $beginning->purchase?->id,
                'plugin_id' => $beginning->plugin->recordId,
                'plugin_use' => $beginning->use,
                'purpose' => $beginning->purpose,
                'charge_reference' => $reference,
                'amount' => $amount->amount,
                'currency' => $amount->currency,
                'description' => $beginning->description,
                'method_saving' => $beginning->methodSaving,
                'secret_fingerprint' => self::fingerprint($secret),
                'company_reference' => $start->providerReference,
                'return_state' => $beginning->state,
                'return_address' => $beginning->returnAddress,
                'cancel_address' => $beginning->cancelAddress,
                'expires_at' => $start->expiresAt,
                'attempt_address' => $beginning->attempt->address,
                'attempt_link' => $beginning->attempt->linkId,
                'attempt_signed_in' => $beginning->attempt->payerPersonId !== null,
                ...$this->keyColumns->columns($beginning->startedBy ?? ActedBy::system(), 'checkouts', 'started'),
            ]);
            $checkout->save();
            foreach ($parts as $position => [$line, $part]) {
                (new CheckoutLine(['checkout_id' => $checkout->id, 'invoice_line_id' => $line->id, 'position' => $position, 'amount' => $part]))->save();
            }
            $this->log->info('Checkout begun', ['checkoutId' => $checkout->public_id, 'purpose' => $checkout->purpose->value, 'amount' => $checkout->amount]);

            return new StartedCheckout(new CheckoutView($checkout, CheckoutsState::Open, $beginning->plugin->id, null, null, $start->presentation, $beginning->purchase?->publicId()), $secret);
        });
    }

    /**
     * Complete a checkout with what the payer's entry gave: order its charge, or push the saving of its
     * method, and keep the entry for the worker. A checkout completed already answers as it stands.
     *
     * @param  Checkout  $checkout  The checkout, its secret proven.
     * @param  array<array-key, mixed>  $entry  What the payer's entry gave, as it came.
     * @return CheckoutView|Refusal A refusal with code `invalidArgument` for an entry that cannot be read or holds
     *                              what could be a card's number; `nothingOwed` where what it pays is owed
     *                              no more, or is being paid by another charge, or a purchase's total
     *                              changed; `purchaseExpired`, `paymentUnderWay`, `agreementNeeded`,
     *                              `codeRefused` or what its type answers, for a purchase; `pluginNotOffered`,
     *                              `currencyRefused`, `inChargeElsewhere` or `notFound` as the charger
     *                              answers its order; `pluginNotOffered` too where its plugin is switched
     *                              off; `notFound` too where an invoice it pays has another
     *                              payer now; `checkoutExpired` past the time the payment company gave it;
     *                              `overLimit` where its own sources have reached the number of declines
     *                              ({@see CheckoutGuard::checkComplete()}).
     */
    public function complete(Checkout $checkout, #[\SensitiveParameter] array $entry): CheckoutView|Refusal
    {
        $refused = PaymentCheckoutCompletion::refusalOfEntry($entry);
        if ($refused !== null) {
            return $refused;
        }

        return $this->connections->connection()->transaction(function () use ($checkout, $entry): CheckoutView|Refusal {
            // The plugin's row first, before the checkout's and the payer's, so it is not switched off before
            // what the completion records commits (INT-15).
            $pluginOn = $this->pluginRecords->isOnForTransaction($checkout->plugin_id);
            $fresh = $this->locked($checkout);
            if ($fresh->completed_at !== null) {
                return $this->view($fresh);
            }
            if (! $pluginOn) {
                return new Refusal(RefusalCode::PluginNotOffered, 'This way to pay cannot be used now.', 'The checkout\'s plugin is off (INT-15).');
            }
            if ($this->hasExpired($fresh)) {
                return self::expired();
            }
            if ($fresh->purchase_id === null && $this->payerMoved($fresh)) {
                return StandardRefusals::notFound();
            }
            $allowed = $this->guard->checkComplete($this->attemptOf($fresh));
            if ($allowed instanceof Refusal) {
                return $allowed;
            }
            $plugin = $this->pluginOf($fresh);
            if ($plugin === null) {
                return new Refusal(RefusalCode::PluginNotOffered, 'This way to pay cannot be used now.', 'The checkout\'s plugin is no longer installed.');
            }
            if ($fresh->purchase_id !== null) {
                $charge = $this->chargePurchase($fresh, $plugin);
                if ($charge instanceof Refusal) {
                    return $charge;
                }
            } elseif (! $fresh->savesOnly()) {
                $charge = $this->charger->chargeEntry($this->orderOf($fresh, $plugin));
                if ($charge instanceof Refusal) {
                    return $charge;
                }
                if ($charge->public_id !== $fresh->charge_reference) {
                    return new Refusal(RefusalCode::NothingOwed, 'This is being paid already.', 'Another charge not yet settled already pays a line of the checkout.');
                }
            }
            $this->entries->keep($fresh, $entry);
            $fresh->completed_at = $this->now();
            $fresh->save();
            if ($fresh->savesOnly()) {
                $this->jobs->dispatch((new CompleteMethodCheckout($fresh->public_id))->onQueue($this->queue->name));
            }
            $this->log->info('Checkout completed', ['checkoutId' => $fresh->public_id]);

            return $this->view($fresh);
        });
    }

    /**
     * Begin a checkout that failed again at its plugin, under a new reference, for what it was begun
     * for: a fresh presentation after a decline. It keeps its secret.
     *
     * @param  Checkout  $checkout  The checkout, its secret proven.
     * @param  ?string  $challengeAnswer  The answer to the guard's challenge, as sent; null for none.
     * @param  bool  $callerIsSomebody  Whether the caller trying it again is somebody, never asked a challenge.
     * @return CheckoutView|Refusal A refusal with code `notFailed` for a checkout that has not failed;
     *                              `checkoutExpired` past the time the payment company first gave it,
     *                              which a retry never moves; `nothingOwed` where what it pays is owed no more,
     *                              or, for a purchase, where its discount code's use went to another order
     *                              after the decline; for a purchase,
     *                              `purchaseExpired`, `paymentUnderWay`, `agreementNeeded` or what its
     *                              type answers; `challengeNeeded`,
     *                              `checkoutPaused`, `pluginNotOffered` or `unavailable` as for beginning one,
     *                              `pluginNotOffered` too where the payment settings no longer offer its plugin
     *                              for what it pays.
     */
    public function retry(Checkout $checkout, ?string $challengeAnswer, bool $callerIsSomebody): CheckoutView|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($checkout, $challengeAnswer, $callerIsSomebody): CheckoutView|Refusal {
            $fresh = $this->locked($checkout);
            if ($this->stateOf($fresh) !== CheckoutsState::Failed) {
                return new Refusal(RefusalCode::NotFailed, 'Only a payment that was declined is tried again.', 'The checkout has not failed, so it is not begun again.');
            }
            if ($this->hasExpired($fresh)) {
                return self::expired();
            }
            $changed = $fresh->purchase_id !== null ? ($this->purchaseRefusal($fresh) ?? $this->claimedAgain($fresh)) : $this->owedRefusal($fresh);
            if ($changed !== null) {
                return $changed;
            }
            $plugin = $this->pluginOf($fresh);
            if ($plugin === null) {
                return new Refusal(RefusalCode::PluginNotOffered, 'This way to pay cannot be used now.', 'The checkout\'s plugin is no longer installed.');
            }
            // A retry begins it again, so it asks the payment settings again, for the column its start asked (PAY-4).
            $offered = $this->offers->offeredFor($plugin->id->value, self::useOf($fresh));
            if ($offered instanceof Refusal) {
                return $offered;
            }
            $payments = $this->handed($plugin);
            if ($payments instanceof Refusal) {
                return $payments;
            }
            $allowed = $this->guard->checkStart($this->attemptOf($fresh)->withCaller($callerIsSomebody), $challengeAnswer);
            if ($allowed instanceof Refusal) {
                return $allowed;
            }
            $reference = $this->ids->next()->value;
            $start = $this->beginAt($payments, $reference, new Money($fresh->amount, $fresh->currency), $fresh->method_saving->saves(), $fresh->description, $fresh->return_address, $fresh->cancel_address, $fresh->return_state);
            if ($start instanceof Refusal) {
                return $start;
            }
            $fresh->fill([
                'charge_reference' => $reference,
                'company_reference' => $start->providerReference,
                'encrypted_entry' => null,
                'completed_at' => null,
                'sent_at' => null,
                'settled_at' => null,
                'saved_payment_method_id' => null,
                'failure_reason' => null,
            ]);
            $fresh->save();
            $this->log->info('Checkout begun again', ['checkoutId' => $fresh->public_id]);

            return new CheckoutView($fresh, CheckoutsState::Open, $plugin->id, null, null, $start->presentation, $this->purchases->byKey($fresh->purchase_id)?->publicId());
        });
    }

    /**
     * A checkout as read now.
     *
     * @param  Checkout  $checkout  The checkout.
     *
     * @throws \LogicException For a checkout whose plugin has no record, which a foreign key prevents.
     */
    public function view(Checkout $checkout): CheckoutView
    {
        $state = $this->stateOf($checkout);
        $charge = $checkout->savesOnly() ? null : $this->chargeOf($checkout);
        $payment = $state === CheckoutsState::Succeeded && $charge !== null ? $this->ledger->paymentByReference($charge->public_id) : null;
        $pluginId = PublicId::fromText((string) $this->methods->pluginIdOf($checkout->plugin_id));
        if ($pluginId instanceof Refusal) {
            throw new \LogicException('A checkout names the record of its plugin.');
        }

        return new CheckoutView(
            $checkout,
            $state,
            $pluginId,
            $state !== CheckoutsState::Failed ? null : ($charge !== null ? $charge->failure_reason : $checkout->failure_reason),
            $payment?->publicId(),
            null,
            $this->purchases->byKey($checkout->purchase_id)?->publicId(),
        );
    }

    /**
     * Where a checkout stands, derived: open until it is completed, or expired once its time has passed
     * first; then as the charge under its reference
     * stands, or, for one that only saves a method, as its own outcome.
     *
     * @param  Checkout  $checkout  The checkout.
     */
    public function stateOf(Checkout $checkout): CheckoutsState
    {
        if ($checkout->completed_at === null) {
            return $this->hasExpired($checkout) ? CheckoutsState::Expired : CheckoutsState::Open;
        }
        if ($checkout->savesOnly()) {
            return match (true) {
                $checkout->settled_at === null => CheckoutsState::Pending,
                $checkout->saved_payment_method_id !== null => CheckoutsState::Succeeded,
                default => CheckoutsState::Failed,
            };
        }

        return match ($this->chargeOf($checkout)?->state) {
            PaymentsChargeState::Succeeded => CheckoutsState::Succeeded,
            PaymentsChargeState::Failed => CheckoutsState::Failed,
            PaymentsChargeState::Dropped => CheckoutsState::Dropped,
            PaymentsChargeState::Ordered, PaymentsChargeState::Sending, PaymentsChargeState::Pending, null => CheckoutsState::Pending,
        };
    }

    /**
     * The charge a checkout ordered under its reference; null before it is completed, and for one that
     * only saves a method.
     *
     * @param  Checkout  $checkout  The checkout.
     */
    public function chargeOf(Checkout $checkout): ?Charge
    {
        return Charge::query()->where('public_id', $checkout->charge_reference)->first();
    }

    /**
     * The checkout a charge was ordered by: the one whose reference it took; null for none.
     *
     * @param  Charge  $charge  The charge.
     */
    public function ofCharge(Charge $charge): ?Checkout
    {
        return Checkout::query()->where('charge_reference', $charge->public_id)->first();
    }

    /**
     * The checkout guard's attempt a checkout was started with, rebuilt from what it kept: the caller's
     * address, the link the payment came through and, for a payer who paid while signed in, the payer.
     *
     * @param  Checkout  $checkout  The checkout.
     */
    public function attemptOf(Checkout $checkout): CheckoutAttempt
    {
        $purchase = $this->purchases->byKey($checkout->purchase_id);
        if ($purchase !== null) {
            return $this->purchases->attemptOf($purchase, $checkout->attempt_address, $checkout->attempt_signed_in);
        }
        $payer = $checkout->attempt_signed_in ? Person::query()->whereKey($checkout->person_id)->value('public_id') : null;

        return new CheckoutAttempt($checkout->attempt_address, null, $checkout->attempt_link, null, is_string($payer) ? $payer : null);
    }

    /**
     * How many checkouts that only save a method a plugin has completed and not yet settled, for whether
     * it may be switched off.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    public function savingWaitingAt(InstalledPlugin $plugin): int
    {
        return $plugin->recordId === null ? 0 : Checkout::query()->where('plugin_id', $plugin->recordId)->where('amount', 0)
            ->whereNotNull('completed_at')->whereNull('settled_at')->count();
    }

    /**
     * The parts a beginning pays: each line of its invoices that owes something, with what it owes, or
     * the refusal of invoices never charged here, that owe nothing, or with a line owed on whose term has
     * ended ({@see EndedTerms}).
     *
     * @param  CheckoutBeginning  $beginning  The beginning.
     * @return list<array{0: InvoiceLine, 1: int}>|Refusal
     *
     * @throws \LogicException For an invoice the payer does not pay.
     */
    private function partsOf(CheckoutBeginning $beginning): array|Refusal
    {
        $currency = $this->ledger->currency();
        $lines = [];
        foreach ($beginning->invoices as $invoice) {
            if ($invoice->presentPayerKey() !== $beginning->payer?->id) {
                throw new \LogicException('A checkout pays only invoices its payer pays.');
            }
            if ($invoice->currency !== $currency) {
                return new Refusal(RefusalCode::CurrencyRefused, 'This invoice is not in the currency the organization charges in, so it is not paid here.', "An invoice in {$invoice->currency} is never charged while the organization charges in {$currency} (PAY-5).");
            }
            foreach ($this->ledger->linesOf($invoice) as $line) {
                if ($this->charger->isBilledElsewhere($line)) {
                    return new Refusal(RefusalCode::InChargeElsewhere, 'This is billed by another system, so it is not paid here.', 'A line for something another system bills, or of an invoice an import brought that its source still bills, is never charged here (MIG-14).');
                }
                $lines[] = $line;
            }
        }
        $figures = $this->ledger->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
        $parts = [];
        foreach ($lines as $line) {
            $owed = isset($figures[$line->id]) ? $figures[$line->id]->owed() : 0;
            if ($owed > 0) {
                $parts[] = [$line, $owed];
            }
        }

        if ($parts === []) {
            return new Refusal(RefusalCode::NothingOwed, 'Nothing is owed on this, so there is nothing to pay.', 'Every line of the invoices owes nothing.');
        }
        if ($this->endedTerms->firstEnded(array_map(static fn (array $part): InvoiceLine => $part[0], $parts)) !== null) {
            return Charger::termEnded();
        }

        return $parts;
    }

    /**
     * Begin a checkout at its plugin, inside the caller's transaction and before anything is written.
     *
     * @param  GuardedPaymentPlugin  $payments  The plugin, guarded.
     * @param  string  $reference  The id of the charge it will order.
     * @param  Money  $amount  What it charges.
     * @param  bool  $saveMethod  Whether it saves the method entered.
     * @param  string  $description  What it is for.
     * @param  ?string  $returnAddress  A redirect's return address.
     * @param  ?string  $cancelAddress  A redirect's cancel address.
     * @param  ?string  $state  A redirect's state.
     */
    private function beginAt(GuardedPaymentPlugin $payments, string $reference, Money $amount, bool $saveMethod, string $description, ?string $returnAddress, ?string $cancelAddress, ?string $state): PaymentCheckout|Refusal
    {
        try {
            $request = new PaymentCheckoutRequest($reference, CheckoutEntries::keyOf($reference), $amount, $saveMethod, $description, $returnAddress, $cancelAddress, $state);
        } catch (\InvalidArgumentException $wrong) {
            return new Refusal(RefusalCode::InvalidArgument, 'This payment cannot be begun as it was asked.', $wrong->getMessage());
        }

        return $payments->createCheckout($request);
    }

    /**
     * The plugin as the registry hands it for a new checkout, or the refusal of one that takes none.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function handed(InstalledPlugin $plugin): GuardedPaymentPlugin|Refusal
    {
        $handed = $plugin->fits() === true ? $this->registry->paymentPlugin($plugin) : null;
        if (! $handed instanceof GuardedPaymentPlugin) {
            return new Refusal(RefusalCode::PluginNotOffered, 'This way to pay cannot be used now.', 'The plugin does not fit, or is off (INT-15).');
        }

        return $handed;
    }

    /**
     * Order the charge of a checkout of a purchase, in the transaction that completes it: the type's locks
     * and the purchase's, then every check of paying it again, the checkout's amount held to the purchase's
     * total less the credit it holds, the use of the discount code kept with it claimed (PAY-17, R622), and the order of a charge
     * with no lines.
     *
     * @param  Checkout  $checkout  The checkout, locked.
     * @param  InstalledPlugin  $plugin  Its plugin.
     * @return Charge|Refusal A refusal with code `purchaseExpired`, `paymentUnderWay`, `agreementNeeded` or
     *                        what its type answers; `nothingOwed` where the purchase's total is no longer what
     *                        the checkout was begun for; `codeRefused` where its code can no longer be used;
     *                        and the charger's own.
     */
    private function chargePurchase(Checkout $checkout, InstalledPlugin $plugin): Charge|Refusal
    {
        $refused = $this->purchaseRefusal($checkout);
        if ($refused !== null) {
            return $refused;
        }
        $purchase = $this->purchases->byKey($checkout->purchase_id) ?? throw new \LogicException('A checkout of a purchase names its purchase.');
        $unclaimed = $this->purchasePrices->claim($purchase);
        if ($unclaimed !== null) {
            return $unclaimed;
        }
        $payer = $purchase->buyer_person_id === null ? null : Person::query()->whereKey($purchase->buyer_person_id)->first();
        $starter = $checkout->started_by_person_id;
        $orderedBy = $starter === null || $starter === $purchase->buyer_person_id ? null : Person::query()->whereKey($starter)->first();

        return $this->charger->chargePurchase(new PurchaseChargeOrder($payer, $plugin, $checkout->charge_reference, new Money($checkout->amount, $checkout->currency), PaymentsChargeOrigin::Checkout, $checkout->description, CheckoutEntries::keyOf($checkout->charge_reference), $orderedBy));
    }

    /**
     * Why the purchase a checkout pays cannot be charged now, asked under the type's locks and the
     * purchase's; null where it can.
     *
     * @param  Checkout  $checkout  The checkout, locked.
     */
    private function purchaseRefusal(Checkout $checkout): ?Refusal
    {
        $purchase = $this->purchases->byKey($checkout->purchase_id) ?? throw new \LogicException('A checkout of a purchase names its purchase.');
        if ($purchase->completed_at === null && $purchase->unfulfilled_reason === null) {
            $this->purchaseTypes->of($purchase->type)->lockForPlacing($this->purchases->facts($purchase));
        }
        $locked = $this->purchases->locked($purchase);
        $refused = $this->purchases->refusalToPay($locked);
        if ($refused !== null) {
            return $refused;
        }
        if ($this->purchaseCredits->due($locked) !== $checkout->amount) {
            return new Refusal(RefusalCode::NothingOwed, 'What this costs has changed since this payment was begun. Start it again.', 'The purchase\'s total, less the credit it holds, is no longer the amount the checkout was begun for.');
        }

        return null;
    }

    /**
     * Claim again, under the code's lock, the use of the discount code a purchase keeps, for a checkout of
     * it tried again after a decline: the claim stopped counting when the charge failed, and its use may
     * have gone to another order since.
     *
     * @param  Checkout  $checkout  The checkout of a purchase, locked.
     * @return ?Refusal A refusal with code `nothingOwed` where the code can no longer be used, so the price
     *                  it was begun for is not the price now; null where the use is claimed, or there is none.
     */
    private function claimedAgain(Checkout $checkout): ?Refusal
    {
        $purchase = $this->purchases->byKey($checkout->purchase_id) ?? throw new \LogicException('A checkout of a purchase names its purchase.');
        if ($this->purchasePrices->claim($this->purchases->locked($purchase)) === null) {
            return null;
        }

        return new Refusal(RefusalCode::NothingOwed, 'What this costs has changed since this payment was begun. Start it again.', 'The discount code the purchase keeps can no longer be used, so its total is no longer the amount the checkout was begun for.');
    }

    /**
     * Why a checkout of invoices pays more than is owed now; null where each line still owes its part.
     *
     * @param  Checkout  $checkout  The checkout.
     */
    private function owedRefusal(Checkout $checkout): ?Refusal
    {
        $parts = $this->linesOf($checkout);
        $figures = $this->ledger->figures(array_map(static fn (array $part): int => $part[0]->id, $parts));
        foreach ($parts as [$line, $part]) {
            if (! isset($figures[$line->id]) || $figures[$line->id]->owed() < $part) {
                return new Refusal(RefusalCode::NothingOwed, 'What is owed has changed since this payment was begun. Start it again.', 'A line owes less now than the part of it the checkout was begun for.');
            }
        }

        return null;
    }

    /**
     * The order a completed checkout makes: its payer's charge under its reference, for the part of each
     * of its lines, recorded under the admin or the integration key that started it for the payer.
     *
     * @param  Checkout  $checkout  The checkout.
     * @param  InstalledPlugin  $plugin  Its plugin.
     */
    private function orderOf(Checkout $checkout, InstalledPlugin $plugin): EntryChargeOrder
    {
        $payer = Person::query()->whereKey($checkout->person_id)->firstOrFail();
        $starter = $checkout->started_by_person_id;
        $keyStarter = $checkout->started_by_integration_key_id === null ? null : $this->keys->byRowId($checkout->started_by_integration_key_id);
        $person = $starter === null || $starter === $checkout->person_id ? null : Person::query()->whereKey($starter)->first();
        $orderedBy = $keyStarter !== null ? ActedBy::key($keyStarter) : ($person === null ? null : ActedBy::person($person));

        return new EntryChargeOrder($payer, $plugin, $checkout->charge_reference, $this->linesOf($checkout), PaymentsChargeOrigin::Checkout, $checkout->description, CheckoutEntries::keyOf($checkout->charge_reference), $orderedBy);
    }

    /**
     * A checkout's lines, with the part of each, in order.
     *
     * @param  Checkout  $checkout  The checkout.
     * @return list<array{0: InvoiceLine, 1: int}>
     */
    private function linesOf(Checkout $checkout): array
    {
        $parts = array_values(CheckoutLine::query()->where('checkout_id', $checkout->id)->orderBy('position')->get()->all());
        $lines = InvoiceLine::query()->whereIn('id', array_map(static fn (CheckoutLine $part): int => $part->invoice_line_id, $parts))->get()->keyBy('id');
        $paired = [];
        foreach ($parts as $part) {
            $line = $lines->get($part->invoice_line_id);
            if ($line instanceof InvoiceLine) {
                $paired[] = [$line, $part->amount];
            }
        }

        return $paired;
    }

    /**
     * What a checkout is for, the column of the payment settings it asked as it was begun
     * ({@see PaymentPluginUse::forCheckout()}), recorded then so that a retry asks the same column and
     * decides nothing afresh.
     *
     * @param  Checkout  $checkout  The checkout, one that may be begun again.
     *
     * @throws \LogicException For one that records no column, which only a checkout finished before the
     *                         column was recorded does, and such a one is never begun again.
     */
    private static function useOf(Checkout $checkout): PaymentPluginUse
    {
        return $checkout->plugin_use ?? throw new \LogicException('A checkout that may be begun again records the column it asked.');
    }

    /**
     * The plugin a checkout is at, as installed now; null for one no longer installed.
     *
     * @param  Checkout  $checkout  The checkout.
     */
    private function pluginOf(Checkout $checkout): ?InstalledPlugin
    {
        return $this->methods->installedPlugin($checkout->plugin_id);
    }

    /**
     * The checkout as it stands now, locked for the transaction.
     *
     * @param  Checkout  $checkout  The checkout.
     */
    private function locked(Checkout $checkout): Checkout
    {
        return Checkout::query()->whereKey($checkout->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Whether a checkout is past the time the payment company gave it.
     *
     * @param  Checkout  $checkout  The checkout.
     */
    private function hasExpired(Checkout $checkout): bool
    {
        return $checkout->expires_at !== null && $checkout->expires_at < $this->now();
    }

    /**
     * The refusal of a checkout past its time.
     */
    private static function expired(): Refusal
    {
        return new Refusal(RefusalCode::CheckoutExpired, 'This payment was begun too long ago and has expired. Start it again.', 'The checkout is past the time the payment company gave it (expiresAt), so it is not completed or tried again.');
    }

    /**
     * Whether an invoice a checkout pays has another payer now than the one it was begun for, as a
     * household's payer changes (D218).
     *
     * @param  Checkout  $checkout  The checkout, of invoices.
     */
    private function payerMoved(Checkout $checkout): bool
    {
        $invoiceKeys = array_values(array_unique(array_map(static fn (array $part): int => $part[0]->invoice_id, $this->linesOf($checkout))));
        foreach (Invoice::query()->whereIn('id', $invoiceKeys)->get() as $invoice) {
            if ($invoice->presentPayerKey() !== $checkout->person_id) {
                return true;
            }
        }

        return false;
    }

    /**
     * The time now.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now());
    }
}
