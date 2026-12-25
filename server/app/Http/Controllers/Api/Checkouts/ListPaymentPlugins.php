<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Checkouts;

use App\Http\Requests\Checkouts\ListPaymentPluginsRequest;
use App\Http\Resources\Checkouts\CheckoutsPlugin;
use App\Services\Checkouts\PaymentPluginOffers;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * List the payment plugins offered for a checkout, in order (PAY-4, PAY-25).
 *
 * Anyone may read it, so a payment form shows the ways to pay before the payer types anything: each
 * plugin the payment settings give a yes in the column the checkout asks, in that column's order, that
 * takes a checkout now, with how its checkout is shown and whether it saves the method entered. A client
 * asks the column of what is paid: the `checkoutUse` an invoice or a purchase answers, `recurringCharges`
 * for a checkout that saves a payment method, and `adminCharges` where the caller pays or saves a method
 * for someone else. An empty list means no way to pay is set up for it. Held whole and paged by the
 * shared pager, and a cursor goes on only in the column it was given for.
 */
final readonly class ListPaymentPlugins
{
    /**
     * @param  PaymentPluginOffers  $offers  The plugins on offer.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private PaymentPluginOffers $offers,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the plugins offered now for a use.
     *
     * @param  ListPaymentPluginsRequest  $request  Which column, and the page.
     * @return Page<CheckoutsPlugin>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListPaymentPluginsRequest $request): Page|Refusal
    {
        $use = $request->use();
        $sliced = $this->pager->slice($this->offers->offered($use), $request->page(), static fn (InstalledPlugin $plugin): string => $plugin->id->value, boundTo: 'paymentPlugins:'.$use->value);
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return $sliced->withItems(array_map(CheckoutsPlugin::of(...), $sliced->items));
    }
}
