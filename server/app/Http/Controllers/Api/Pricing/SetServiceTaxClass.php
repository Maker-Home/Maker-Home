<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Http\Requests\Pricing\SetServiceTaxClassRequest;
use App\Http\Resources\Pricing\ServiceTaxClass;
use App\Models\Services\Service;
use App\Services\Services\Services;
use App\Support\Refusal;

/**
 * Set an extra service's lines apart in a tax class, or put them back in the class of their type of line
 * (docs/design.md PAY-66, PAY-67, PAY-72): its lines are taxed from then on as that class is. Setting it
 * apart in a taxed class takes the advice it was set apart on, which the service's row keeps, so its audit
 * entry carries it. A price already worked out keeps the taxes it was worked out with, and a line already
 * invoiced keeps the class it was priced in.
 *
 * Whether a service's lines are taxed is a decision of the tax table, so it is made under the tax table's
 * permission, `money.taxTable.manage`, which is for a person only (PRM-14), with a standing reauthentication,
 * and never by the operations that make or change a service.
 */
final readonly class SetServiceTaxClass
{
    /**
     * @param  Services  $services  The services, which set a service apart through the tax table.
     */
    public function __construct(private Services $services) {}

    /**
     * Set it apart.
     *
     * @param  SetServiceTaxClassRequest  $request  The class's key, or null, and the advice.
     * @param  Service  $serviceId  The service the path names.
     * @return ServiceTaxClass|Refusal A refusal: `unknownReference` naming `taxClassKey` for a key no class
     *                                 has; `malformed` naming `advisedBy` for a taxed class with nobody's
     *                                 advice.
     */
    public function __invoke(SetServiceTaxClassRequest $request, Service $serviceId): ServiceTaxClass|Refusal
    {
        $service = $this->services->setTaxClass($serviceId, $request->taxClassKey(), $request->advisedBy());

        return $service instanceof Refusal ? $service : new ServiceTaxClass($service->public_id, $service->tax_class_key);
    }
}
