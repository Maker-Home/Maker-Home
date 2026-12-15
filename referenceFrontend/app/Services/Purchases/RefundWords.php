<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\ApiClient\Purchase;
use App\ApiClient\PurchaseRefundState;
use App\Support\Admin\MoneyAmount;

/**
 * Where the money of a purchase that was paid and could not be given is, as one sentence for the buyer
 * (docs/design.md PAY-24), drawn after the server's reason on the join page, the donation page and both
 * sides of a session. It works out nothing: the state and the amount are the purchase's `refund` as the
 * server answered it.
 */
final class RefundWords
{
    /**
     * The sentence for the purchase's refund; null where the server gave none, or a state this page does
     * not know, so the page draws the reason alone.
     *
     * @param  Purchase  $purchase  The purchase as the server answered it.
     */
    public static function of(Purchase $purchase): ?string
    {
        $refund = $purchase->refund;
        if ($refund === null) {
            return null;
        }
        $amount = MoneyAmount::shown($refund->amount->amount, $refund->amount->currency);

        return match ($refund->state) {
            PurchaseRefundState::UnderWay => $amount.' is being refunded to the payment method you used.',
            PurchaseRefundState::Refunded => $amount.' was refunded to the payment method you used.',
            PurchaseRefundState::HeldAsCredit => $amount.' is held as credit until an admin decides.',
            PurchaseRefundState::ReleasedAsCredit => $amount.' was added to your credit.',
            default => null,
        };
    }
}
