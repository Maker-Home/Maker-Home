<?php

declare(strict_types=1);

namespace App\Http\Resources\Ledger;

use App\Enums\Purchases\PurchaseState;
use App\Enums\Purchases\PurchaseType;
use App\Http\Resources\Purchases\PurchaseSubject;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\PublicId;
use App\Support\Purchases\PaidPurchase;

/**
 * The purchase a payment paid for, as a payment's answer names it (PAY-2, PAY-41): what it
 * buys and from what, where it stands, and why it was not given, so the treasurer deciding on a payment
 * that could not be applied reads what it was for.
 */
#[Example(['id' => 'Bs5kD8tL', 'type' => 'registration', 'state' => 'open', 'unfulfilledReason' => null])]
final readonly class LedgerPaymentPurchase
{
    /**
     * @param  PublicId  $id  The purchase's id.
     * @param  PurchaseType  $type  What it buys.
     * @param  ?PurchaseSubject  $subject  What it buys from: a session or a plan, with its name as it was when the purchase was made; null for a donation's own purchase.
     * @param  PurchaseState  $state  Where it stands, worked out when asked.
     * @param  ?string  $unfulfilledReason  Why what it bought could not be given, in plain words; null unless it is unfulfilled.
     */
    public function __construct(
        public PublicId $id,
        public PurchaseType $type,
        public ?PurchaseSubject $subject,
        #[Derived] public PurchaseState $state,
        public ?string $unfulfilledReason,
    ) {}

    /**
     * The answer for a purchase a payment paid for.
     *
     * @param  PaidPurchase  $paid  The purchase and where it stands.
     */
    public static function of(PaidPurchase $paid): self
    {
        $purchase = $paid->purchase;

        return new self(
            $purchase->publicId(),
            $purchase->type,
            PurchaseSubject::of($purchase),
            $paid->state,
            $purchase->unfulfilled_reason,
        );
    }
}
