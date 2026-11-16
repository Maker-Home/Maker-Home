<?php

declare(strict_types=1);

namespace App\Support\Checkouts;

use App\Contracts\Capabilities\PaymentPresentation;
use App\Enums\Checkouts\CheckoutsState;
use App\Enums\Integrations\PaymentFailureReason;
use App\Models\Checkouts\Checkout;
use App\Support\PublicId;

/**
 * A checkout as read (docs/design.md PAY-2, PAY-24): the record, where it stands, why it failed, the
 * payment it made, the plugin it is at and the purchase it pays, and, where it was just begun or begun again, how it is shown.
 * Nothing in it names the payer.
 */
final readonly class CheckoutView
{
    /**
     * @param  Checkout  $checkout  The record.
     * @param  CheckoutsState  $state  Where it stands, derived.
     * @param  PublicId  $pluginId  The plugin it is at.
     * @param  ?PaymentFailureReason  $failureReason  Why it failed; null unless it failed.
     * @param  ?PublicId  $paymentId  The payment it made on the ledger; null unless it was paid.
     * @param  ?PaymentPresentation  $presentation  How it is shown; null but where it was just begun.
     * @param  ?PublicId  $purchaseId  The purchase it pays; null for one of invoices or a method.
     */
    public function __construct(
        public Checkout $checkout,
        public CheckoutsState $state,
        public PublicId $pluginId,
        public ?PaymentFailureReason $failureReason,
        public ?PublicId $paymentId,
        public ?PaymentPresentation $presentation = null,
        public ?PublicId $purchaseId = null,
    ) {}
}
