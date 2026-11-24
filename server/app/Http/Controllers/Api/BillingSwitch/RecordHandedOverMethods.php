<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\BillingSwitch;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Http\Requests\BillingSwitch\RecordHandedOverMethodsRequest;
use App\Http\Resources\Payments\PaymentsHandOver;
use App\Services\Payments\PaymentMethods;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Record saved methods another payment company handed over to this plugin's payment company (docs/design.md PAY-48, W-91
 * step 2): each pair gives a saved method's old token and its new token here. Each method found waits
 * until the plugin says the payment company holds the new token, which a worker asks it afterwards; it then becomes the
 * saved method in place of the old, at this payment company, and the member does nothing. A pair that names no
 * saved method is not recorded. Refused unless the plugin declares that it receives methods this way.
 * It asks for a standing reauthentication.
 */
final readonly class RecordHandedOverMethods
{
    /**
     * @param  PaymentMethods  $methods  The saved methods.
     */
    public function __construct(private PaymentMethods $methods) {}

    /**
     * Record them.
     *
     * @param  RecordHandedOverMethodsRequest  $request  The pairs.
     * @param  InstalledPlugin  $pluginId  The plugin the path named, which the methods were handed to.
     * @return PaymentsHandOver|Refusal A refusal with code `pluginNotOffered` for a plugin that is not a
     *                                  payment plugin, does not declare that it receives handed-over
     *                                  methods, or is off or does not fit.
     */
    public function __invoke(RecordHandedOverMethodsRequest $request, InstalledPlugin $pluginId): PaymentsHandOver|Refusal
    {
        if ($pluginId->manifest->capability !== Capability::PaymentInterface) {
            return new Refusal(RefusalCode::PluginNotOffered, 'That plugin is not a payment plugin.', 'The plugin is not a payment plugin.');
        }
        $ordered = $this->methods->orderHandOver($pluginId, $request->pairs());

        return $ordered instanceof Refusal ? $ordered : PaymentsHandOver::of($ordered);
    }
}
