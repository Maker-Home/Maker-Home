<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Http\Resources\Services\Service as ServiceAnswer;
use App\Http\Resources\Services\ServiceUnit as ServiceUnitAnswer;
use App\Models\Services\Service;
use App\Models\Services\ServiceUnit;

/**
 * The answers of the services operations, each read with what it carries beside the record: a service with
 * its terms and its counts of units, a unit with its service's id and whether it is held. A page is read
 * together, one query for each kind of fact.
 */
final readonly class ServiceAnswers
{
    /**
     * @param  Services  $services  The services' terms.
     * @param  ServiceUnits  $units  The units, their counts and which are held.
     */
    public function __construct(
        private Services $services,
        private ServiceUnits $units,
    ) {}

    /**
     * The answers for services, in the order given.
     *
     * @param  list<Service>  $services  The services.
     * @return list<ServiceAnswer>
     */
    public function services(array $services): array
    {
        $terms = $this->services->termsOf($services);
        $counts = $this->units->countsOf($services);

        return array_map(static fn (Service $service): ServiceAnswer => ServiceAnswer::of($service, $terms[$service->id], $counts[$service->id]), $services);
    }

    /**
     * The answer for one service.
     *
     * @param  Service  $service  The service.
     */
    public function service(Service $service): ServiceAnswer
    {
        return $this->services([$service])[0];
    }

    /**
     * The answers for units of one service, in the order given.
     *
     * @param  Service  $service  Their service.
     * @param  list<ServiceUnit>  $units  The units.
     * @return list<ServiceUnitAnswer>
     */
    public function units(Service $service, array $units): array
    {
        $held = $this->units->heldOf($units);

        return array_map(static fn (ServiceUnit $unit): ServiceUnitAnswer => ServiceUnitAnswer::of($unit, $service->public_id, in_array($unit->id, $held, true)), $units);
    }

    /**
     * The answer for one unit.
     *
     * @param  ServiceUnit  $unit  The unit.
     */
    public function unit(ServiceUnit $unit): ServiceUnitAnswer
    {
        return ServiceUnitAnswer::of($unit, $this->units->servicePublicId($unit), $this->units->heldOf([$unit]) !== []);
    }
}
