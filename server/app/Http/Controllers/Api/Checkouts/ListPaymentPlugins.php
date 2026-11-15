<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Checkouts;

use App\Http\Resources\Checkouts\CheckoutsPlugin;
use App\Http\Resources\Checkouts\CheckoutsPluginList;
use App\Services\Checkouts\PaymentPluginOffers;
use App\Support\Integrations\InstalledPlugin;

/**
 * List the payment plugins on offer for a checkout, in order (docs/design.md PAY-4, PAY-25, D137).
 *
 * Anyone may read it, so a payment form shows the ways to pay before the payer types anything: each
 * plugin that takes a new checkout now, the ones the organization offers first first, with how its
 * checkout is shown and whether it saves the method entered. A plugin that is closing or history only
 * takes no new checkout and is not listed.
 */
final readonly class ListPaymentPlugins
{
    /**
     * @param  PaymentPluginOffers  $offers  The plugins on offer.
     */
    public function __construct(private PaymentPluginOffers $offers) {}

    /**
     * The plugins on offer now.
     */
    public function __invoke(): CheckoutsPluginList
    {
        return new CheckoutsPluginList(array_map(static fn (InstalledPlugin $plugin): CheckoutsPlugin => CheckoutsPlugin::of($plugin), $this->offers->offered()));
    }
}
