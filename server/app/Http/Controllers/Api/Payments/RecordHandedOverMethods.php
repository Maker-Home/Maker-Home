<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Payments;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Http\Requests\Payments\RecordHandedOverMethodsRequest;
use App\Http\Resources\Payments\PaymentsHandOver;
use App\Services\Payments\PaymentMethods;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * Record saved methods another payment company handed over to this provider (docs/design.md PAY-48, W-91
 * step 2): each pair gives a saved method's old token and its new token here. Each method found waits
 * until the provider says it holds the new token, which a worker asks it afterwards; it then becomes the
 * saved method in place of the old, at this provider, and the member does nothing. A pair that names no
 * saved method is not recorded. Refused unless the provider declares that it receives methods this way.
 * It asks for a fresh proof each time.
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
     * @param  InstalledProvider  $providerId  The provider the path named, which the methods were handed to.
     * @return PaymentsHandOver|Refusal A refusal with code `providerNotOffered` for a provider that is not a
     *                                  payment provider, does not declare that it receives handed-over
     *                                  methods, or takes on nothing new.
     */
    public function __invoke(RecordHandedOverMethodsRequest $request, InstalledProvider $providerId): PaymentsHandOver|Refusal
    {
        if ($providerId->manifest->capability !== Capability::PaymentProvider) {
            return new Refusal(RefusalCode::ProviderNotOffered, 'That provider does not keep payment methods.', 'The provider is not a payment provider.');
        }
        $ordered = $this->methods->orderHandOver($providerId, $request->pairs());

        return $ordered instanceof Refusal ? $ordered : PaymentsHandOver::of($ordered);
    }
}
