<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Payments;

use App\Http\Requests\Payments\SettleChargeByHandRequest;
use App\Http\Resources\Payments\PaymentsCharge;
use App\Models\Payments\Charge;
use App\Services\Payments\ChargeWorker;
use App\Services\Payments\PaymentsReader;
use App\Support\Refusal;

/**
 * Settle by hand a charge that could not be settled (docs/design.md PAY-16): an admin who has looked at
 * the payment company's own records states what they show. Taken, with the company's id for the charge
 * and the day, records the payment exactly as the worker would have; not taken records the charge as
 * failed and frees its lines to be paid again. Only a charge sent or pending for longer than the setting
 * `paymentsChargeStuckAfterSeconds` is settled this way, which the settling job reports at error on each
 * run until it is; the change is audited under the admin. It is for a person only, asks for a reauthentication
 * each time, and is refused without an `Idempotency-Key`.
 */
final readonly class SettleChargeByHand
{
    /**
     * @param  ChargeWorker  $worker  Settles it, under the charge's lock.
     * @param  PaymentsReader  $reader  Reads the charge back for the answer.
     */
    public function __construct(private ChargeWorker $worker, private PaymentsReader $reader) {}

    /**
     * Settle it.
     *
     * @param  SettleChargeByHandRequest  $request  What the company's records show.
     * @param  Charge  $chargeId  The charge the path named.
     * @return PaymentsCharge|Refusal The charge as it now stands. A refusal with code `chargeNotStuck` for
     *                                a charge that is not sent or pending past the setting's age, or that
     *                                the worker is working now.
     */
    public function __invoke(SettleChargeByHandRequest $request, Charge $chargeId): PaymentsCharge|Refusal
    {
        $settled = $this->worker->settleByHand($chargeId, $request->companyReference(), $request->takenOn());

        return $settled instanceof Refusal ? $settled : PaymentsCharge::of($this->reader->chargeView($settled));
    }
}
