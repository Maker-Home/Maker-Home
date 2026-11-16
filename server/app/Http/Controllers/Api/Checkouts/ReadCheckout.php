<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Checkouts;

use App\Http\Requests\Checkouts\ReadCheckoutRequest;
use App\Http\Resources\Checkouts\CheckoutsCheckout;
use App\Models\Checkouts\Checkout;
use App\Services\Checkouts\CheckoutCallers;
use App\Services\Checkouts\Checkouts;
use App\Support\Refusal;

/**
 * Read a checkout (docs/design.md PAY-24; decision 24 of the plan): open, pending, succeeded with the
 * payment it made, or failed with its reason. A client that completed one reads it until it is settled.
 *
 * Anyone may read it with the checkout's secret, in the query: its id alone is answered as a checkout
 * that does not exist, and a wrong secret is counted against the caller's address. It carries no field of
 * a person.
 */
final readonly class ReadCheckout
{
    /**
     * @param  Checkouts  $checkouts  Reads it.
     * @param  CheckoutCallers  $callers  The reauthentication of its secret.
     */
    public function __construct(
        private Checkouts $checkouts,
        private CheckoutCallers $callers,
    ) {}

    /**
     * Read it.
     *
     * @param  ReadCheckoutRequest  $request  The secret.
     * @param  Checkout  $checkoutId  The checkout the path named.
     * @return CheckoutsCheckout|Refusal A refusal with code `notFound` for a wrong secret.
     */
    public function __invoke(ReadCheckoutRequest $request, Checkout $checkoutId): CheckoutsCheckout|Refusal
    {
        $proven = $this->callers->proven($request, $checkoutId, $request->secret());

        return $proven instanceof Refusal ? $proven : CheckoutsCheckout::of($this->checkouts->view($checkoutId));
    }
}
