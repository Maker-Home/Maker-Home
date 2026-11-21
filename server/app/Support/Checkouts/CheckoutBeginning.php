<?php

declare(strict_types=1);

namespace App\Support\Checkouts;

use App\Contracts\Payments\CheckoutAttempt;
use App\Enums\Checkouts\CheckoutMethodSaving;
use App\Enums\Checkouts\CheckoutPurpose;
use App\Enums\Payments\PaymentPluginUse;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Services\Checkouts\Checkouts;
use App\Support\ActedBy;
use App\Support\Integrations\InstalledPlugin;

/**
 * A checkout to begin (docs/design.md PAY-2, PAY-24, PAY-25; decisions 23 and 24 of the plan): whose
 * money, the invoices it pays (none for one that only saves a method or pays a purchase), the purchase
 * it pays, if any, the plugin, the column of the payment settings that offered it, what it is for, what it
 * does with the method entered, what the payer's statement may say, a redirect's two addresses and its
 * state, who starts it as the checkout guard counts it, the answer to the guard's challenge, the person
 * who starts it and the admin who starts it for the payer. {@see Checkouts::begin()} begins it.
 */
final readonly class CheckoutBeginning
{
    /**
     * @param  ?Person  $payer  Whose money, and whose method is saved; null only for a purchase whose buyer is not on record yet.
     * @param  list<Invoice>  $invoices  The invoices it pays, each the payer's; none for one that only saves a method.
     * @param  InstalledPlugin  $plugin  The plugin it is begun at.
     * @param  PaymentPluginUse  $use  The column of the payment settings it asked ({@see PaymentPluginUse::forCheckout()}), kept so that a retry asks it again.
     * @param  CheckoutPurpose  $purpose  What it is for.
     * @param  CheckoutMethodSaving  $methodSaving  What it does with the method entered.
     * @param  string  $description  What it is for, as the payer's statement may show it.
     * @param  ?string  $returnAddress  Where a payer sent away comes back after going through with it.
     * @param  ?string  $cancelAddress  Where a payer sent away comes back after turning back.
     * @param  ?string  $state  The value that names it on the way back.
     * @param  CheckoutAttempt  $attempt  Who starts it, as the checkout guard counts it.
     * @param  ?string  $challengeAnswer  The answer to the guard's challenge, as sent; null for none.
     * @param  ?ActedBy  $startedBy  Who starts it: a person, or an integration key that called alone; null for a caller with neither, such as a visitor buying.
     * @param  ?Person  $orderedBy  The admin who starts it for the payer; null where the payer does.
     * @param  ?Purchase  $purchase  The purchase it pays, for its whole total; null for one of invoices or a method.
     *
     * @throws \InvalidArgumentException When it pays nothing and saves nothing, pays invoices and saves only, pays a purchase
     *                                   and invoices too, names no payer for anything but a purchase, or gives only some
     *                                   of the redirect's values.
     */
    public function __construct(
        public ?Person $payer,
        public array $invoices,
        public InstalledPlugin $plugin,
        public PaymentPluginUse $use,
        public CheckoutPurpose $purpose,
        public CheckoutMethodSaving $methodSaving,
        public string $description,
        public ?string $returnAddress,
        public ?string $cancelAddress,
        public ?string $state,
        public CheckoutAttempt $attempt,
        public ?string $challengeAnswer,
        public ?ActedBy $startedBy,
        public ?Person $orderedBy = null,
        public ?Purchase $purchase = null,
    ) {
        if (($purpose === CheckoutPurpose::Purchase) !== ($purchase !== null) || ($purchase !== null && $invoices !== [])) {
            throw new \InvalidArgumentException('A checkout of a purchase names the purchase and no invoice.');
        }
        if ($payer === null && $purpose !== CheckoutPurpose::Purchase) {
            throw new \InvalidArgumentException('Only a checkout of a purchase may name no payer yet.');
        }
        if ($purpose !== CheckoutPurpose::Purchase && ($purpose === CheckoutPurpose::SavedMethod) !== ($invoices === [])) {
            throw new \InvalidArgumentException('A checkout pays invoices, or only saves a method and names none.');
        }
        if ($purpose === CheckoutPurpose::SavedMethod && ! $methodSaving->saves()) {
            throw new \InvalidArgumentException('A checkout that pays nothing saves a method.');
        }
        $given = array_filter([$returnAddress, $cancelAddress, $state], static fn (?string $value): bool => $value !== null);
        if ($given !== [] && count($given) !== 3) {
            throw new \InvalidArgumentException('The return address, the cancel address and the state are given together.');
        }
    }
}
