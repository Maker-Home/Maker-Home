<?php

declare(strict_types=1);

namespace App\Services\Admin\Money;

use App\ApiClient\ApiClient;
use App\ApiClient\LedgerPayment;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;

/**
 * The disputes that keep one payment from being refunded here (docs/design.md PAY-11, W-16): a dispute
 * that is open, or one that its refunds name, which a lost dispute or a chargeback recorded by hand
 * does. The payment's read names no dispute of its own, so the open ones are found on the first page of
 * the open disputes, which is the queue the treasurer works and is short, read only for a caller who may
 * see disputes. A dispute past that page, or one the caller may not see, is not found here: the API then
 * refuses the refund itself, in its own words.
 */
final readonly class PaymentDisputes
{
    /** The open disputes read to find a payment's: the largest page the API gives. */
    public const int PAGE_SIZE = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  Whether the caller may see disputes.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
    ) {}

    /**
     * The disputes of the payment that stop a refund of it, oldest refund's first, the open ones after.
     *
     * @param  LedgerPayment  $payment  The payment, as read.
     * @return list<string> Each dispute's id, once.
     */
    public function stoppingRefunds(LedgerPayment $payment): array
    {
        $found = [];
        foreach ($payment->refunds as $refund) {
            if ($refund->disputeId !== null) {
                $found[] = $refund->disputeId;
            }
        }
        if ($this->access->holds(PermissionKey::MoneyDisputeView)) {
            $open = $this->api->listDisputes(true, null, self::PAGE_SIZE);
            if (! $open instanceof Refusal) {
                foreach ($open->items as $dispute) {
                    if ($dispute->paymentId === $payment->id) {
                        $found[] = $dispute->id;
                    }
                }
            }
        }

        return array_values(array_unique($found));
    }
}
