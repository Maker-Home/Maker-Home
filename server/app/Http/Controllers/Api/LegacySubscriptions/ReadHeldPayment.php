<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\LegacySubscriptions;

use App\Http\Resources\LegacySubscriptions\HeldPayment as HeldPaymentAnswer;
use App\Models\LegacySubscriptions\HeldPayment;
use App\Services\LegacySubscriptions\HeldPayments;
use Illuminate\Http\Request;

/**
 * Read a payment that a payment company took for a subscription it runs itself and that matched no member
 * here (docs/design.md PAY-55, QUE-3): the treasurer opens it from its item in the queue of unmatched
 * payments. It answers what was taken, when, the payer's email address at the company and why it is held,
 * and, once it was assigned, the membership and the payment it became, or when it was given back.
 */
final readonly class ReadHeldPayment
{
    /**
     * @param  HeldPayments  $held  The held payment as it stands.
     */
    public function __construct(private HeldPayments $held) {}

    /**
     * The held payment.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  HeldPayment  $heldPaymentId  The held payment the path named.
     */
    public function __invoke(Request $request, HeldPayment $heldPaymentId): HeldPaymentAnswer
    {
        return $this->held->answerOf($heldPaymentId);
    }
}
