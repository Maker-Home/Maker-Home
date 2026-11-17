<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Contracts\Services\UnitOccupancy;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Services\Service;
use App\Models\Services\ServiceUnit;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The numbered units of extra services (docs/design.md SVC-1, SVC-2, SVC-12): the one place a unit is
 * added, changed, retired, found and listed, and the one answer to which units of a service are free.
 * Who may do each is the permission function's; each change is audited.
 *
 * A unit's number is its own within its service among the units not retired, compared without regard to
 * case: adding or renumbering a unit takes its service's row for update before it looks, so two at once
 * take turns, and an index holds the rule beneath. A unit is free while it is neither retired nor held,
 * and whether it is held is {@see UnitOccupancy}'s answer, so the free units are right before holdings
 * exist and after. A held unit is not retired: the holding ends and the unit is found empty first. A unit
 * retired stays retired. A unit added is offered to the service's waitlist under the service's lock
 * (SVC-10).
 */
final readonly class ServiceUnits
{
    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  CursorPager  $pager  Pages the list.
     * @param  UnitOccupancy  $occupancy  Which units are held.
     * @param  MembershipDays  $days  The moment a unit is retired.
     * @param  ServiceWaitlists  $waitlists  Offers a unit added.
     */
    public function __construct(
        private ConnectionInterface $database,
        private CursorPager $pager,
        private UnitOccupancy $occupancy,
        private MembershipDays $days,
        private ServiceWaitlists $waitlists,
    ) {}

    /**
     * Add a unit to a service that hands out numbered units, and offer it to the service's waitlist.
     *
     * @param  Service  $service  The service.
     * @param  string  $number  Its number.
     * @param  string  $location  Where it is.
     * @return ServiceUnit|Refusal A refusal: `serviceNotNumbered` for a service that hands out no numbered
     *                             units; `unitNumberTaken` naming `number` for a number another unit of the
     *                             service not retired has.
     */
    public function add(Service $service, string $number, string $location): ServiceUnit|Refusal
    {
        if (! $service->numbered) {
            return new Refusal(RefusalCode::ServiceNotNumbered, 'This service hands out no numbered units.', 'The service was made with numbered false, which never changes.');
        }

        return $this->database->transaction(function () use ($service, $number, $location): ServiceUnit|Refusal {
            $locked = Service::query()->whereKey($service->id)->lockForUpdate()->firstOrFail();
            if ($this->numberTaken($service->id, $number, null)) {
                return self::numberTakenRefusal($number);
            }
            $unit = new ServiceUnit(['service_id' => $service->id, 'number' => $number, 'location' => $location]);
            $unit->save();
            $this->waitlists->offer($locked);

            return $unit;
        });
    }

    /**
     * Change a unit's number or where it is: each given, and nothing else. A change that changes nothing
     * writes nothing.
     *
     * @param  ServiceUnit  $unit  The unit; it is given the stored values after the change.
     * @param  ?string  $number  A new number; null to keep it.
     * @param  ?string  $location  Where it is now; null to keep it.
     * @return ServiceUnit|Refusal A refusal with code `unitNumberTaken` naming `number` for a number another
     *                             unit of the service not retired has.
     */
    public function change(ServiceUnit $unit, ?string $number, ?string $location): ServiceUnit|Refusal
    {
        return $this->database->transaction(function () use ($unit, $number, $location): ServiceUnit|Refusal {
            Service::query()->whereKey($unit->service_id)->lockForUpdate()->firstOrFail();
            $stored = ServiceUnit::query()->whereKey($unit->id)->lockForUpdate()->firstOrFail();
            if ($number !== null && ! $stored->isRetired() && $this->numberTaken($stored->service_id, $number, $stored->id)) {
                return self::numberTakenRefusal($number);
            }
            $stored->fill(array_filter(['number' => $number, 'location' => $location], static fn (?string $value): bool => $value !== null));
            if ($stored->isDirty()) {
                $stored->save();
            }
            $unit->setRawAttributes($stored->getAttributes(), true);

            return $unit;
        });
    }

    /**
     * Retire a unit, so it is never free again. A unit retired already is answered as it is.
     *
     * @param  ServiceUnit  $unit  The unit; it is given the stored values after the change.
     * @return ServiceUnit|Refusal A refusal with code `unitHeld` for a unit that is held.
     */
    public function retire(ServiceUnit $unit): ServiceUnit|Refusal
    {
        return $this->database->transaction(function () use ($unit): ServiceUnit|Refusal {
            $stored = ServiceUnit::query()->whereKey($unit->id)->lockForUpdate()->firstOrFail();
            if (! $stored->isRetired()) {
                if ($this->occupancy->heldOf([$stored]) !== []) {
                    return new Refusal(RefusalCode::UnitHeld, 'This unit is held, so it is deleted only once it is given up and found empty.', 'The unit is held.');
                }
                $stored->setAttribute('retired_at', $this->days->now());
                $stored->save();
            }
            $unit->setRawAttributes($stored->getAttributes(), true);

            return $unit;
        });
    }

    /**
     * A unit by its public id, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?ServiceUnit
    {
        return ServiceUnit::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of a service's units, the oldest first, retired ones included.
     *
     * @param  Service  $service  The service.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<ServiceUnit>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Service $service, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = ServiceUnit::query()->where('service_id', $service->id)->orderBy('id');

        /** @var Page<ServiceUnit>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * The free units of a service, the oldest first: neither retired nor held. None for a service that
     * hands out no numbered units.
     *
     * @param  Service  $service  The service.
     * @return list<ServiceUnit>
     */
    public function free(Service $service): array
    {
        /** @var list<ServiceUnit> $live */
        $live = array_values(ServiceUnit::query()->where('service_id', $service->id)->whereNull('retired_at')->orderBy('id')->get()->all());
        $held = $this->occupancy->heldOf($live);

        return array_values(array_filter($live, static fn (ServiceUnit $unit): bool => ! in_array($unit->id, $held, true)));
    }

    /**
     * How many units each service has that are not retired, and how many of those are free; null for a
     * service that hands out no numbered units.
     *
     * @param  list<Service>  $services  The services.
     * @return array<int, ?array{units: int, free: int}> By the services' row keys.
     */
    public function countsOf(array $services): array
    {
        $counts = [];
        $numbered = [];
        foreach ($services as $service) {
            $counts[$service->id] = $service->numbered ? ['units' => 0, 'free' => 0] : null;
            if ($service->numbered) {
                $numbered[] = $service->id;
            }
        }
        if ($numbered === []) {
            return $counts;
        }
        /** @var list<ServiceUnit> $live */
        $live = array_values(ServiceUnit::query()->whereIn('service_id', $numbered)->whereNull('retired_at')->orderBy('id')->get()->all());
        $held = $this->occupancy->heldOf($live);
        foreach ($live as $unit) {
            $count = $counts[$unit->service_id] ?? ['units' => 0, 'free' => 0];
            $count['units']++;
            if (! in_array($unit->id, $held, true)) {
                $count['free']++;
            }
            $counts[$unit->service_id] = $count;
        }

        return $counts;
    }

    /**
     * Which of some units are held.
     *
     * @param  list<ServiceUnit>  $units  The units.
     * @return list<int> The row keys of those held.
     */
    public function heldOf(array $units): array
    {
        return $this->occupancy->heldOf($units);
    }

    /**
     * The public id of a unit's service.
     *
     * @param  ServiceUnit  $unit  The unit.
     */
    public function servicePublicId(ServiceUnit $unit): string
    {
        return (string) Service::query()->whereKey($unit->service_id)->value('public_id');
    }

    /**
     * Whether another unit of a service that is not retired has a number, without regard to case.
     *
     * @param  int  $serviceId  The service's row key.
     * @param  string  $number  The number.
     * @param  ?int  $exceptUnitId  The unit being renumbered, which does not count; null for none.
     */
    private function numberTaken(int $serviceId, string $number, ?int $exceptUnitId): bool
    {
        $query = ServiceUnit::query()->where('service_id', $serviceId)->whereNull('retired_at')->whereRaw('lower(number) = lower(?)', [$number]);
        if ($exceptUnitId !== null) {
            $query->whereKeyNot($exceptUnitId);
        }

        return $query->exists();
    }

    /**
     * The refusal of a number another unit has.
     *
     * @param  string  $number  The number.
     */
    private static function numberTakenRefusal(string $number): Refusal
    {
        return new Refusal(RefusalCode::UnitNumberTaken, "Another unit of this service is numbered {$number} already.", 'A unit of the service that is not retired has that number, compared without regard to case.', ['number' => 'In use by another unit of the service.']);
    }
}
