<?php

declare(strict_types=1);

namespace App\Http\Resources\Checkouts;

use App\Enums\Checkouts\CheckoutPurpose;
use App\Enums\Checkouts\CheckoutsState;
use App\Enums\Integrations\PaymentFailureReason;
use App\Http\Resources\Memberships\Money;
use App\Support\Checkouts\CheckoutView;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A checkout, as the API gives it (PAY-2, PAY-24, `reference/ledger.md`):
 * where it stands, what it charges and whether it saves the method entered, and, once it is settled, the
 * payment it made or why it failed. It carries no field of a person, so it is read with its secret alone.
 * A client that completed one reads it until it is settled. Its presentation is given in the answer that began
 * it, or began it again, and is null on a read.
 */
#[Example(['id' => 'Bs5kD8tL', 'state' => 'open', 'purpose' => 'invoices', 'purchaseId' => null, 'pluginId' => 'Pm3xR7cV', 'savesMethod' => false, 'description' => 'Sample Workshop membership', 'expiresAt' => '2030-05-04T19:30:00Z', 'failureReason' => null, 'paymentId' => null])]
final readonly class CheckoutsCheckout
{
    /**
     * @param  PublicId  $id  The checkout's id, which is no credential.
     * @param  CheckoutsState  $state  Where it stands: open waits for the payer's entry, and pending waits to be settled.
     * @param  CheckoutPurpose  $purpose  What it is for.
     * @param  ?PublicId  $purchaseId  The purchase it pays; null for one of invoices or one that only saves a method.
     * @param  PublicId  $pluginId  The payment plugin it is at.
     * @param  Money  $amount  What it charges; nothing for one that only saves a method.
     * @param  bool  $savesMethod  Whether the method entered is saved, to be charged later.
     * @param  string  $description  What it is for, as the payer's statement may show it.
     * @param  ?\DateTimeInterface  $expiresAt  When the payment company lets it run out; null where it does not say.
     * @param  ?PaymentFailureReason  $failureReason  Why it failed; null unless it failed.
     * @param  ?PublicId  $paymentId  The payment it made on the ledger; null unless it was paid.
     * @param  ?CheckoutsPresentation  $presentation  How it is shown; null but in the answer that began it.
     */
    public function __construct(
        public PublicId $id,
        public CheckoutsState $state,
        public CheckoutPurpose $purpose,
        public ?PublicId $purchaseId,
        public PublicId $pluginId,
        public Money $amount,
        public bool $savesMethod,
        public string $description,
        public ?\DateTimeInterface $expiresAt,
        public ?PaymentFailureReason $failureReason,
        public ?PublicId $paymentId,
        public ?CheckoutsPresentation $presentation,
    ) {}

    /**
     * The answer for a checkout as read.
     *
     * @param  CheckoutView  $view  The checkout.
     */
    public static function of(CheckoutView $view): self
    {
        $checkout = $view->checkout;

        return new self(
            $checkout->publicId(),
            $view->state,
            $checkout->purpose,
            $view->purchaseId,
            $view->pluginId,
            new Money($checkout->amount, $checkout->currency),
            $checkout->method_saving->saves(),
            $checkout->description,
            $checkout->expires_at,
            $view->failureReason,
            $view->paymentId,
            $view->presentation === null ? null : CheckoutsPresentation::of($view->presentation),
        );
    }
}
