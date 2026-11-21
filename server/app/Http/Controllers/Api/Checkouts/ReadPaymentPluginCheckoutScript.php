<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Checkouts;

use App\Http\Resources\Checkouts\CheckoutsHosts;
use App\Http\Resources\Checkouts\CheckoutsScript;
use App\Services\Checkouts\PaymentPluginOffers;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Read a payment plugin's own checkout script (docs/design.md SEC-18; decision 23 of the plan): its text,
 * its integrity value and the hosts a page that runs it must allow, by directive.
 *
 * A frontend serves the script from its own origin, so it holds no code for any one payment company, and
 * a checkout page allows only the hosts that plugin's manifest names. Anyone may read it. A plugin that is
 * not a payment plugin offered for anything (one with no yes in any column of the payment settings), and
 * one offered that sends the payer to its company's own page and so has no script, is answered as not found.
 */
final readonly class ReadPaymentPluginCheckoutScript
{
    /**
     * @param  PaymentPluginOffers  $offers  The plugins on offer, and their scripts.
     */
    public function __construct(private PaymentPluginOffers $offers) {}

    /**
     * The script.
     *
     * @param  InstalledPlugin  $pluginId  The plugin the path named.
     * @return CheckoutsScript|Refusal A refusal with code `notFound` for a plugin that is not a payment
     *                                 plugin on offer, or that has no script.
     */
    public function __invoke(InstalledPlugin $pluginId): CheckoutsScript|Refusal
    {
        $plugin = $this->offers->offeredForAny($pluginId->id->value);
        $script = $plugin === null ? null : $this->offers->scriptOf($plugin);
        if ($plugin === null || $script === null) {
            return StandardRefusals::notFound();
        }

        return new CheckoutsScript($script, PaymentPluginOffers::integrityOf($script), CheckoutsHosts::of($plugin->manifest->checkoutHosts));
    }
}
