<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Checkouts;

use App\Http\Requests\Checkouts\RetryCheckoutRequest;
use App\Http\Resources\Checkouts\CheckoutsCheckout;
use App\Models\Checkouts\Checkout;
use App\Services\Checkouts\CheckoutCallers;
use App\Services\Checkouts\Checkouts;
use App\Support\Refusal;

/**
 * Try a declined checkout again (docs/design.md PAY-2, PAY-21, SEC-12): it is begun again at its plugin,
 * for what it was begun for, and the answer is the checkout, open, with a fresh presentation. It keeps its
 * secret. The checkout guard is asked again first.
 *
 * Anyone may call it with the checkout's secret: its id alone is answered as a checkout that does not
 * exist, and a wrong secret is counted against the caller's address.
 */
final readonly class RetryCheckout
{
    /**
     * @param  Checkouts  $checkouts  Begins it again.
     * @param  CheckoutCallers  $callers  The reauthentication of its secret.
     */
    public function __construct(
        private Checkouts $checkouts,
        private CheckoutCallers $callers,
    ) {}

    /**
     * Try it again.
     *
     * @param  RetryCheckoutRequest  $request  The secret, and the answer to a challenge.
     * @param  Checkout  $checkoutId  The checkout the path named.
     * @return CheckoutsCheckout|Refusal A refusal with code `notFound` for a wrong secret; `notFailed` for a
     *                                   checkout that has not failed; `nothingOwed`, `challengeNeeded`,
     *                                   `checkoutPaused`, `pluginNotOffered` or `unavailable` as beginning
     *                                   it is refused.
     */
    public function __invoke(RetryCheckoutRequest $request, Checkout $checkoutId): CheckoutsCheckout|Refusal
    {
        $proven = $this->callers->proven($request, $checkoutId, $request->secret());
        if ($proven instanceof Refusal) {
            return $proven;
        }
        $retried = $this->checkouts->retry($checkoutId, $request->challengeAnswer(), $this->callers->isSomebody($request));

        return $retried instanceof Refusal ? $retried : CheckoutsCheckout::of($retried);
    }
}
