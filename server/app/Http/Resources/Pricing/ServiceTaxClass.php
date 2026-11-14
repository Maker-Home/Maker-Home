<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

/**
 * The tax class an extra service's lines are set apart in, as the API gives it (docs/design.md PAY-66,
 * PAY-67).
 */
final readonly class ServiceTaxClass
{
    /**
     * @param  string  $serviceId  The service's id.
     * @param  ?string  $taxClassKey  The key of the class its lines are set apart in; null for the class of
     *                                the kind of line `serviceTerm`.
     */
    public function __construct(
        public string $serviceId,
        public ?string $taxClassKey,
    ) {}
}
