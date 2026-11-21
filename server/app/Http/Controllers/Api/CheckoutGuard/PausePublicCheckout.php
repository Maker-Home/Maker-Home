<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\CheckoutGuard;

use App\Http\Requests\CheckoutGuard\PausePublicCheckoutRequest;
use App\Http\Resources\CheckoutGuard\CheckoutState;
use App\Services\CheckoutGuard\CheckoutConditions;
use App\Services\CheckoutGuard\CheckoutPauses;

/**
 * Pause public checkout, in one step (docs/design.md SEC-12, SEC-29, W-69): from now no public payment
 * form starts a checkout until it is resumed, and a signed-in member paying their own invoice still can.
 *
 * While a pause holds, it stands as it is and nothing changes, whether an admin or the guard made it. Who
 * paused is recorded in the audit trail. It is made from how checkout stood when the admin read it
 * (API-26), and answers how it stands now, with its new tag.
 */
final readonly class PausePublicCheckout
{
    /**
     * @param  CheckoutPauses  $pauses  The pauses.
     * @param  CheckoutConditions  $conditions  How checkout stands after.
     */
    public function __construct(private CheckoutPauses $pauses, private CheckoutConditions $conditions) {}

    /**
     * Pause it.
     *
     * @param  PausePublicCheckoutRequest  $request  Why.
     */
    public function __invoke(PausePublicCheckoutRequest $request): CheckoutState
    {
        $this->pauses->pauseByHand($request->reason());

        return CheckoutState::asSomebodyReads($this->conditions->now());
    }
}
