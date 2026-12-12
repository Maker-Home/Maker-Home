<?php

declare(strict_types=1);

namespace App\Services\Checkouts;

use App\Contracts\Payments\CheckoutGuard;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Checkouts\Checkout;
use App\Models\Payments\Charge;
use App\Support\Checkouts\CheckoutPurposes;
use App\Support\Payments\ChargeFollowUps;

/**
 * What follows a checkout's outcome (docs/design.md SEC-12, PAY-24; decision 24 of the plan): the follow-up
 * of the charges of origin `checkout` ({@see ChargeFollowUps}), and the end of a checkout that only saves
 * a method. Each outcome that was paid or declined is noted to the checkout guard with the attempt rebuilt
 * from the checkout, under the charge's public id, or the checkout's own for one that only saves a method,
 * so an outcome noted again for one charge is counted once; the guard writes its counts once the
 * outermost transaction has ended. A charge dropped unsent is neither, and is not noted. A checkout that was paid tells its purpose's part
 * ({@see CheckoutPurposes}), in the transaction that records the payment. It opens no recovery case: a
 * payer at a checkout is there, and sees it decline.
 */
final readonly class CheckoutOutcomes
{
    /**
     * @param  Checkouts  $checkouts  Finds a charge's checkout and rebuilds its attempt.
     * @param  CheckoutGuard  $guard  Noted each outcome.
     * @param  CheckoutPurposes  $purposes  Told each checkout paid.
     */
    public function __construct(
        private Checkouts $checkouts,
        private CheckoutGuard $guard,
        private CheckoutPurposes $purposes,
    ) {}

    /**
     * Follow a settled charge of origin `checkout`.
     *
     * @param  Charge  $charge  The charge, succeeded, failed or dropped.
     */
    public function charged(Charge $charge): void
    {
        if ($charge->origin !== PaymentsChargeOrigin::Checkout) {
            return;
        }
        $checkout = $this->checkouts->ofCharge($charge);
        if ($checkout === null || $charge->state === PaymentsChargeState::Dropped) {
            return;
        }
        $paid = $charge->state === PaymentsChargeState::Succeeded;
        $this->guard->recordResult($charge->public_id, $this->checkouts->attemptOf($checkout), null, $paid);
        if ($paid) {
            $this->purposes->tellPaid($checkout);
        }
    }

    /**
     * Follow a checkout that only saves a method, settled.
     *
     * @param  Checkout  $checkout  The checkout, settled.
     */
    public function saved(Checkout $checkout): void
    {
        $saved = $checkout->saved_payment_method_id !== null;
        $this->guard->recordResult($checkout->public_id, $this->checkouts->attemptOf($checkout), null, $saved);
        if ($saved) {
            $this->purposes->tellPaid($checkout);
        }
    }
}
