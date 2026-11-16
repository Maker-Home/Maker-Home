<?php

declare(strict_types=1);

namespace App\Support\Payments;

use App\Enums\Payments\PaymentsChargeOrigin;
use App\Models\People\Person;
use App\Services\Payments\Charger;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * A charge to order for a purchase before its invoice exists (docs/design.md PAY-2, PAY-16): the buyer
 * where one is on record and nobody otherwise, the plugin the purchase's checkout was begun at, the id it
 * was begun under, which the charge takes, the amount it was begun for, what ordered it, what the payer's
 * statement may say, and the admin who orders it for the buyer. It names no line: placing the purchase when
 * the charge succeeds raises the invoice and gives the charge its lines and its payer. {@see Charger} orders
 * it.
 */
final readonly class PurchaseChargeOrder
{
    /**
     * @param  ?Person  $payer  The buyer on record; null for one not on record yet.
     * @param  InstalledPlugin  $plugin  The plugin the checkout was begun at.
     * @param  string  $reference  The id the checkout was begun under: the charge's public id.
     * @param  Money  $amount  What it charges, above nothing.
     * @param  PaymentsChargeOrigin  $origin  What ordered it, whose follow-up is told how it ended.
     * @param  string  $description  What it is for, as the payer's statement may show it.
     * @param  string  $originKey  What made it, unique, so the same completion made twice is one charge.
     * @param  ?Person  $orderedBy  The admin who orders it for the buyer; null otherwise.
     *
     * @throws \InvalidArgumentException When the amount is not above nothing, or a value is not of its shape.
     */
    public function __construct(
        public ?Person $payer,
        public InstalledPlugin $plugin,
        public string $reference,
        public Money $amount,
        public PaymentsChargeOrigin $origin,
        public string $description,
        public string $originKey,
        public ?Person $orderedBy = null,
    ) {
        if ($amount->amount <= 0) {
            throw new \InvalidArgumentException('A purchase\'s charge charges something.');
        }
        if (! PaymentFields::isReference($reference) || trim($originKey) === '') {
            throw new \InvalidArgumentException('A purchase\'s charge is named by the checkout\'s reference and an origin key.');
        }
        if (trim($description) === '' || mb_strlen($description) > ChargeOrder::DESCRIPTION_MAX_LENGTH || ! PaymentFields::isWords($description)) {
            throw new \InvalidArgumentException('A charge says what it is for in plain words of 1 to '.ChargeOrder::DESCRIPTION_MAX_LENGTH.' characters.');
        }
    }
}
