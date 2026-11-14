<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Services\Service as ServiceAnswer;
use App\Http\Resources\Services\ServiceUnit as ServiceUnitAnswer;
use App\Models\Services\Service;
use App\Models\Services\ServiceTerm;
use App\Models\Services\ServiceUnit;
use App\Support\Api\Caller;

/**
 * The answers of the services operations, each read with what it carries beside the record: a service with
 * its terms and its counts of units, a unit with its service's id and whether it is held. A page is read
 * together, one query for each kind of fact.
 *
 * A service is answered whole only to a caller who may manage services, for every service (SVC-1, SVC-2).
 * Anyone else is given a service only while it is offered, with only the terms it is offered on and
 * without the tax class its lines are set apart in, and is answered of any other service as of an id
 * that names nothing.
 */
final readonly class ServiceAnswers
{
    /**
     * @param  Services  $services  The services' terms.
     * @param  ServiceUnits  $units  The units, their counts and which are held.
     * @param  PermissionAnswer  $permissions  Whether a caller may manage every service.
     */
    public function __construct(
        private Services $services,
        private ServiceUnits $units,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Whether the caller is answered services whole: true where they may manage every service, by a
     * live role or a key's grant.
     *
     * @param  Caller  $caller  Who is calling; nobody included.
     */
    public function wholeFor(Caller $caller): bool
    {
        return $this->permissions->holdsForEveryRecord($caller, Permission::MoneyServiceManage) === true;
    }

    /**
     * The answers for services, in the order given.
     *
     * @param  list<Service>  $services  The services; for an answer that is not whole, only offered ones.
     * @param  bool  $whole  Whether each is answered whole, every term and the tax class with it, or with
     *                       only the terms it is offered on and no tax class.
     * @return list<ServiceAnswer>
     */
    public function services(array $services, bool $whole): array
    {
        $terms = $this->services->termsOf($services);
        $counts = $this->units->countsOf($services);

        return array_map(static fn (Service $service): ServiceAnswer => ServiceAnswer::of(
            $service,
            $whole ? $terms[$service->id] : array_values(array_filter($terms[$service->id], static fn (ServiceTerm $term): bool => $term->offered)),
            $counts[$service->id],
            $whole,
        ), $services);
    }

    /**
     * The answer for one service.
     *
     * @param  Service  $service  The service; for an answer that is not whole, an offered one.
     * @param  bool  $whole  Whether it is answered whole, as {@see services()} says.
     */
    public function service(Service $service, bool $whole): ServiceAnswer
    {
        return $this->services([$service], $whole)[0];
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
