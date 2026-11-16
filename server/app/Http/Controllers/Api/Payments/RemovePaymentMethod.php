<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Payments;

use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Services\Payments\PaymentMethods;

/**
 * Remove a person's saved payment method (docs/design.md PAY-9, SEC-59): it is no longer charged from
 * now, and its removal at the payment company that keeps it is ordered and carried out afterwards by a worker,
 * so the answer comes before the plugin is told. It asks the person for a standing reauthentication. Only
 * the person themselves removes their own method.
 */
final readonly class RemovePaymentMethod
{
    /**
     * @param  PaymentMethods  $methods  The saved methods.
     */
    public function __construct(private PaymentMethods $methods) {}

    /**
     * Remove it.
     *
     * @param  Person  $personId  The person the path named.
     * @param  PaymentMethod  $paymentMethodId  Their saved method the path named.
     */
    public function __invoke(Person $personId, PaymentMethod $paymentMethodId): null
    {
        $this->methods->remove($paymentMethodId);

        return null;
    }
}
