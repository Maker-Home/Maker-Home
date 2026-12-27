<?php

declare(strict_types=1);

namespace App\Http\Resources\Purchases;

use App\Enums\Payments\PaymentPluginUse;
use App\Enums\Purchases\PurchaseState;
use App\Enums\Purchases\PurchaseType;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Pricing\PricingQuote;
use App\Services\Purchases\Purchases;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Memberships\Money as MoneyValue;
use App\Support\PublicId;
use App\Support\Purchases\NewPurchase;
use App\Support\Purchases\PurchaseView;

/**
 * A purchase, as the API gives it (PAY-2): what a person buys before an invoice exists,
 * where it stands, what it buys from and how many, its price, the agreements it asks, the checkout last
 * begun for it and what completing it made. It carries no field of a person, so it is read with its secret
 * alone. A read, a write's answer and the answer that made it are this one type.
 */
#[Example(['id' => 'Bs5kD8tL', 'type' => 'registration', 'state' => 'open', 'expiresAt' => '2030-05-04T18:45:00Z', 'quantity' => 1, 'discountCodeApplied' => false, 'savesMethod' => false, 'checkoutUse' => 'singlePayments', 'checkoutId' => null, 'unfulfilledReason' => null, 'createdAt' => '2030-01-15T14:05:00Z', 'completedAt' => null, 'canceledAt' => null, 'paymentUnderWay' => false])]
final readonly class Purchase
{
    /**
     * @param  PublicId  $id  The purchase's id, which is no credential.
     * @param  PurchaseType  $type  What it buys.
     * @param  PurchaseState  $state  Where it stands, worked out when asked.
     * @param  \DateTimeInterface  $expiresAt  When it stops being payable; for a seat, when the seat is let go.
     * @param  PurchaseSubject  $subject  What it buys from.
     * @param  int  $quantity  Seats, or 1.
     * @param  PricingQuote  $price  Its lines with their discounts and taxes by name, and the total, as last priced; while it is open, priced without a discount code that does not hold for its buyer today, which is what paying it would charge.
     * @param  bool  $discountCodeApplied  Whether a discount code is kept with it and its price takes it; false where none is, or where the code kept does not hold for its buyer today (used up, ended or past its days), which then is left out of the price and dropped at the next payment or change. The code itself is never given.
     * @param  bool  $savesMethod  Whether the card entered is saved for later charges.
     * @param  PaymentPluginUse  $checkoutUse  What its checkout is for, the use listPaymentPlugins is asked with: recurringCharges where it saves the card entered, and singlePayments otherwise. A checkout that asks to save the card asks recurringCharges whatever this says.
     * @param  list<PurchaseAgreement>  $agreements  Each agreement it asks, by agreement, then attendee; at most 25, and none once it is completed.
     * @param  ?PublicId  $checkoutId  The checkout last begun for it; null for none.
     * @param  list<PurchaseMade>  $made  What completing it made; empty until then.
     * @param  ?string  $unfulfilledReason  Why what it bought could not be given, in plain words; null unless it is unfulfilled.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?\DateTimeInterface  $completedAt  When it was completed; null until then.
     * @param  ?\DateTimeInterface  $canceledAt  When it was canceled; null unless it was.
     * @param  bool  $paymentUnderWay  Whether a charge for it is ordered and still to settle: while it is, nothing else pays or cancels it.
     * @param  ?PurchaseRefund  $refund  Where the money of one that could not be given is: being refunded, refunded, held as credit until an admin decides, or released as credit to spend; null unless it is unfulfilled.
     * @param  Money  $creditApplied  What of the buyer's credit comes off its total: what it holds from its first checkout or its completion, no more than its total; while it is open and holds none, the least of the credit the buyer may spend now and its total; 0 for a buyer not on record.
     * @param  Money  $amountDue  What its checkout is for: its total less the credit that comes off, which startPurchaseCheckout is sent as expectedTotal; at 0 it is completed with completePurchase instead.
     */
    public function __construct(
        public PublicId $id,
        public PurchaseType $type,
        #[Derived] public PurchaseState $state,
        public \DateTimeInterface $expiresAt,
        #[Derived] public PurchaseSubject $subject,
        public int $quantity,
        public PricingQuote $price,
        public bool $discountCodeApplied,
        public bool $savesMethod,
        public PaymentPluginUse $checkoutUse,
        #[Derived] #[AtMost(Purchases::MOST_AGREEMENTS)] public array $agreements,
        public ?PublicId $checkoutId,
        #[AtMost(1, NewPurchase::MOST_SEATS)] public array $made,
        public ?string $unfulfilledReason,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $completedAt,
        public ?\DateTimeInterface $canceledAt,
        #[Derived] public bool $paymentUnderWay,
        #[Derived] public ?PurchaseRefund $refund,
        #[Derived] public Money $creditApplied,
        #[Derived] public Money $amountDue,
    ) {}

    /**
     * The answer for a purchase as read.
     *
     * @param  PurchaseView  $view  The purchase.
     */
    public static function of(PurchaseView $view): self
    {
        $purchase = $view->purchase;
        $nothing = new Money(0, $purchase->currency);
        $price = $view->lines === [] ? new PricingQuote([], $nothing, $nothing, $nothing) : PricingQuote::of($view->lines);

        return new self(
            $purchase->publicId(),
            $purchase->type,
            $view->state,
            $purchase->expires_at,
            PurchaseSubject::of($purchase),
            $purchase->quantity,
            $price,
            $view->discountCodeApplied,
            $purchase->saves_method,
            PaymentPluginUse::forCheckout(false, $purchase->saves_method, []),
            array_map(PurchaseAgreement::of(...), $view->agreements),
            $view->checkoutId,
            array_map(PurchaseMade::of(...), $view->made),
            $purchase->unfulfilled_reason,
            $purchase->created_at,
            $purchase->completed_at,
            $purchase->canceled_at,
            $view->paymentUnderWay,
            $view->refund === null ? null : PurchaseRefund::of($view->refund),
            new Money($view->creditApplied, $purchase->currency),
            Money::of(new MoneyValue($price->total->amount, $purchase->currency)->minus(new MoneyValue($view->creditApplied, $purchase->currency))),
        );
    }
}
