<?php

declare(strict_types=1);

namespace App\Services\Checkouts;

use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Enums\Checkouts\CheckoutMethodSaving;
use App\Models\Checkouts\Checkout;
use App\Models\Payments\Charge;
use App\Services\Payments\ChargeWorker;
use App\Support\Memberships\Money;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;

/**
 * What a payer's entry gave at a checkout, while it waits for the worker (docs/design.md PAY-1, PAY-2,
 * SEC-64): kept on the checkout under the keyring, read back only to be handed to the checkout's plugin
 * as a completion, and cleared once what it was given for is settled. It is in no job's payload, no log
 * line, no audit entry (the column is a secret's) and no kept answer: the operation that completes a
 * checkout answers the checkout, never the entry. The entry was asked of
 * {@see PaymentCheckoutCompletion::refusalOfEntry()} before it was kept.
 *
 * The {@see ChargeWorker} reads a charge's completion here, by the reference the charge shares with its
 * checkout, and clears it in the transaction that records the charge's outcome.
 */
final readonly class CheckoutEntries
{
    /** The keyring's purpose for the entries. */
    public const string PURPOSE = 'checkoutEntries';

    /**
     * @param  Keyring  $keyring  Keeps the entries.
     */
    public function __construct(private Keyring $keyring) {}

    /**
     * The keyring's purpose for the entries.
     */
    public static function purpose(): KeyPurpose
    {
        return new KeyPurpose(self::PURPOSE, 1);
    }

    /**
     * The key a checkout's call to its plugin is made under, made from the reference it was begun under,
     * so a repeat completes once.
     *
     * @param  string  $reference  The checkout's reference.
     */
    public static function keyOf(string $reference): string
    {
        return 'checkout:'.$reference;
    }

    /**
     * Keep a payer's entry on its checkout, encrypted. The caller saves the checkout in its transaction.
     *
     * @param  Checkout  $checkout  The checkout.
     * @param  array<array-key, mixed>  $entry  What the payer's entry gave, refused by nothing.
     *
     * @throws \JsonException When it cannot be written as JSON, which an entry of its shape always can.
     */
    public function keep(Checkout $checkout, #[\SensitiveParameter] array $entry): void
    {
        $checkout->encrypted_entry = $this->keyring->encrypt(self::purpose(), json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * The completion a checkout is completed with at its plugin: the checkout as begun, and the payer's
     * entry; null once its entry is cleared, or before it is completed.
     *
     * @param  Checkout  $checkout  The checkout.
     *
     * @throws \JsonException When the entry kept is not JSON, which it always is.
     */
    public function completionOf(Checkout $checkout): ?PaymentCheckoutCompletion
    {
        if ($checkout->encrypted_entry === null) {
            return null;
        }
        $entry = json_decode($this->keyring->decrypt(self::purpose(), $checkout->encrypted_entry), true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($entry)) {
            return null;
        }
        $fields = [];
        foreach ($entry as $key => $value) {
            $fields[(string) $key] = $value;
        }

        return new PaymentCheckoutCompletion(
            $checkout->charge_reference,
            self::keyOf($checkout->charge_reference),
            new Money($checkout->amount, $checkout->currency),
            $checkout->method_saving->saves(),
            $checkout->description,
            $fields,
            $checkout->provider_reference,
        );
    }

    /**
     * The checkout a charge with a payer's entry was ordered by: the one begun under the charge's id;
     * null for a charge of a saved method.
     *
     * @param  Charge  $charge  The charge.
     */
    public function checkoutOf(Charge $charge): ?Checkout
    {
        return $charge->payment_method_id !== null ? null : Checkout::query()->where('charge_reference', $charge->public_id)->first();
    }

    /**
     * The completion of a charge ordered with a payer's entry; null for one whose entry is cleared or
     * whose checkout is not on file.
     *
     * @param  Charge  $charge  The charge.
     *
     * @throws \JsonException As {@see completionOf()}.
     */
    public function completionOfCharge(Charge $charge): ?PaymentCheckoutCompletion
    {
        $checkout = $this->checkoutOf($charge);

        return $checkout === null ? null : $this->completionOf($checkout);
    }

    /**
     * What a charge's checkout does with the method entered.
     *
     * @param  Charge  $charge  The charge.
     */
    public function methodSavingOf(Charge $charge): CheckoutMethodSaving
    {
        $checkout = $this->checkoutOf($charge);

        return $checkout === null ? CheckoutMethodSaving::None : $checkout->method_saving;
    }

    /**
     * Clear the entry of a charge's checkout once the charge is settled, in the transaction that records
     * it, under the checkout's row lock.
     *
     * @param  Charge  $charge  The charge, settled.
     */
    public function clearForCharge(Charge $charge): void
    {
        if ($charge->payment_method_id !== null) {
            return;
        }
        $checkout = Checkout::query()->where('charge_reference', $charge->public_id)->lockForUpdate()->first();
        if ($checkout !== null && $checkout->encrypted_entry !== null) {
            $checkout->encrypted_entry = null;
            $checkout->save();
        }
    }
}
