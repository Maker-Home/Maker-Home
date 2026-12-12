<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Checkouts;

use App\Http\Requests\Checkouts\CompleteCheckoutRequest;
use App\Http\Resources\Checkouts\CheckoutsCheckout;
use App\Models\Checkouts\Checkout;
use App\Services\Checkouts\CheckoutCallers;
use App\Services\Checkouts\Checkouts;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Complete a checkout with what the payer's entry gave (docs/design.md PAY-1, PAY-2, PAY-24; decision 24
 * of the plan): the charge is ordered now and carried out afterwards by a worker, which completes the
 * checkout at its plugin, so the answer is the checkout, pending, which the client reads until it is
 * settled. A checkout that only saves a method is carried out the same way, with no charge.
 *
 * Anyone may call it with the checkout's secret, which is its credential: its id alone is answered as a
 * checkout that does not exist, and a wrong secret is counted against the caller's address. An entry that
 * holds what could be a card's number is refused before anything is recorded, since card details are
 * typed only into the payment company's own fields. The entry waits for the worker encrypted, and is in
 * no answer and no log. A checkout completed already answers as it stands, so completing twice charges
 * once.
 */
final readonly class CompleteCheckout
{
    /**
     * @param  Checkouts  $checkouts  Completes it.
     * @param  CheckoutCallers  $callers  The reauthentication of its secret.
     */
    public function __construct(
        private Checkouts $checkouts,
        private CheckoutCallers $callers,
    ) {}

    /**
     * Complete it.
     *
     * @param  CompleteCheckoutRequest  $request  The secret and the payer's entry.
     * @param  Checkout  $checkoutId  The checkout the path named.
     * @return CheckoutsCheckout|Refusal A refusal with code `notFound` for a wrong secret; `invalidArgument` for
     *                                   an entry that cannot be read or holds what could be a card's number;
     *                                   `nothingOwed` where what it pays is owed no more or is being paid
     *                                   already; `pluginNotOffered`, `currencyRefused` or
     *                                   `inChargeElsewhere` as the order of its charge is refused.
     */
    public function __invoke(CompleteCheckoutRequest $request, Checkout $checkoutId): CheckoutsCheckout|Refusal
    {
        $proven = $this->callers->proven($request, $checkoutId, $request->secret());
        if ($proven instanceof Refusal) {
            return $proven;
        }
        $entry = $request->entry();
        if ($entry === null) {
            return StandardRefusals::invalidArgument(['entry' => 'The entry is an object of what the payer\'s entry gave.']);
        }
        $completed = $this->checkouts->complete($checkoutId, $entry);

        return $completed instanceof Refusal ? $completed : CheckoutsCheckout::of($completed);
    }
}
