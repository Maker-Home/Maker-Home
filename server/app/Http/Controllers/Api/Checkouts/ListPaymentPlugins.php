<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Checkouts;

use App\Http\Requests\Checkouts\ListPaymentPluginsRequest;
use App\Http\Resources\Checkouts\CheckoutsPlugin;
use App\Http\Resources\Checkouts\CheckoutsPluginList;
use App\Services\Checkouts\PaymentPluginOffers;
use App\Support\Integrations\InstalledPlugin;

/**
 * List the payment plugins offered for a checkout, in order (docs/design.md PAY-4, PAY-25, D137).
 *
 * Anyone may read it, so a payment form shows the ways to pay before the payer types anything: each
 * plugin the payment settings give a yes in the column the checkout asks, in that column's order, that
 * takes a checkout now, with how its checkout is shown and whether it saves the method entered. A client
 * asks the column of what is paid: the `checkoutUse` an invoice or a purchase answers, `recurringCharges`
 * for a checkout that saves a payment method, and `adminCharges` where the caller pays or saves a method
 * for someone else. An empty list means no way to pay is set up for it.
 */
final readonly class ListPaymentPlugins
{
    /**
     * @param  PaymentPluginOffers  $offers  The plugins on offer.
     */
    public function __construct(private PaymentPluginOffers $offers) {}

    /**
     * The plugins offered now for a use.
     *
     * @param  ListPaymentPluginsRequest  $request  Which column.
     */
    public function __invoke(ListPaymentPluginsRequest $request): CheckoutsPluginList
    {
        return new CheckoutsPluginList(array_map(static fn (InstalledPlugin $plugin): CheckoutsPlugin => CheckoutsPlugin::of($plugin), $this->offers->offered($request->use())));
    }
}
