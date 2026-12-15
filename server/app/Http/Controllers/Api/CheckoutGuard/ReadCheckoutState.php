<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\CheckoutGuard;

use App\Enums\CheckoutGuard\CheckoutGuardState;
use App\Http\Resources\CheckoutGuard\CheckoutState;
use App\Services\CheckoutGuard\CheckoutChallenges;
use App\Services\CheckoutGuard\CheckoutConditions;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read how public checkout stands (docs/design.md SEC-12, SEC-15): open, with the challenge to show where
 * one is asked of the caller, or paused.
 *
 * Anyone may read it, so a payment form shows a challenge, or says that payments cannot be taken just
 * now, before the payer types anything. While checkout is open and a challenge plugin is on, each read by
 * a caller who is nobody issues a challenge for the form `checkout` and the caller's address; where none
 * can be issued, checkout is paused for the public and the answer says so. A caller who is somebody, a
 * person signed in, a personal token or an integration key calling for itself, is never asked one, so its
 * read answers with no challenge, and the page it draws asks nothing (Caller::isSomebody()). It is how the
 * public forms stand: a signed-in member paying their own invoice is neither asked a challenge nor paused.
 */
final readonly class ReadCheckoutState
{
    /**
     * @param  CheckoutConditions  $conditions  How checkout stands.
     * @param  CheckoutChallenges  $challenges  The challenge to show.
     */
    public function __construct(
        private CheckoutConditions $conditions,
        private CheckoutChallenges $challenges,
    ) {}

    /**
     * How it stands now.
     *
     * @param  Request  $request  The request, which carries the caller's address.
     */
    public function __invoke(Request $request): CheckoutState
    {
        $condition = $this->conditions->now();
        $details = AddressDetails::of($request);
        if ($condition->state !== CheckoutGuardState::Open || Caller::of($request)->isSomebody($details) || ! $this->challenges->canAsk()) {
            return CheckoutState::of($condition);
        }
        $challenge = $this->challenges->issue($details->callerAddress());

        return $challenge instanceof Refusal
            ? new CheckoutState(CheckoutGuardState::Paused, null, null, null)
            : CheckoutState::of($condition, $challenge);
    }
}
