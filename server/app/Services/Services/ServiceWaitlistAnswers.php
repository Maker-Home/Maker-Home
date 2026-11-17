<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Roles\PersonSummary;
use App\Http\Resources\Services\ServiceSummary;
use App\Http\Resources\ServiceWaitlists\ServiceWaitlistEntry as ServiceWaitlistEntryAnswer;
use App\Models\People\Person;
use App\Models\Services\Service;
use App\Models\Services\ServiceHolding;
use App\Models\Services\ServiceWaitlistEntry;
use App\Support\Api\Caller;

/**
 * The answers of the waitlists' operations: each entry read with its service, its person, where it stands,
 * its position and the holding it opened, a page read together, one query for each type of fact. How many
 * offers an entry let run out is given only to a caller who may list the holdings of services. Which of it
 * a caller is given beyond that is the answer writer's, by the visibility class of its person.
 */
final readonly class ServiceWaitlistAnswers
{
    /**
     * @param  ServiceWaitlistReader  $reader  Where each entry stands, and its position.
     * @param  PermissionAnswer  $permissions  Whether the caller may list the holdings of services.
     */
    public function __construct(
        private ServiceWaitlistReader $reader,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * The answers for entries, in the order given.
     *
     * @param  list<ServiceWaitlistEntry>  $entries  The entries.
     * @param  Caller  $caller  Who is calling.
     * @return list<ServiceWaitlistEntryAnswer>
     */
    public function of(array $entries, Caller $caller): array
    {
        if ($entries === []) {
            return [];
        }
        $managed = $this->permissions->holdsForEveryRecord($caller, Permission::MembersServiceHoldingList) === true;
        /** @var array<int, Service> $services */
        $services = Service::query()->whereIn('id', array_unique(array_map(static fn (ServiceWaitlistEntry $entry): int => $entry->service_id, $entries)))->get()->keyBy('id')->all();
        /** @var array<int, Person> $people */
        $people = Person::query()->whereIn('id', array_unique(array_map(static fn (ServiceWaitlistEntry $entry): int => $entry->person_id, $entries)))->get()->keyBy('id')->all();
        $holdingKeys = array_values(array_filter(array_map(static fn (ServiceWaitlistEntry $entry): ?int => $entry->service_holding_id, $entries), static fn (?int $key): bool => $key !== null));
        /** @var array<int, ServiceHolding> $holdings */
        $holdings = $holdingKeys === [] ? [] : ServiceHolding::query()->whereIn('id', $holdingKeys)->get()->keyBy('id')->all();
        $positions = $this->reader->positionsOf($entries);

        return array_map(function (ServiceWaitlistEntry $entry) use ($services, $people, $holdings, $positions, $managed): ServiceWaitlistEntryAnswer {
            $service = $services[$entry->service_id];

            return new ServiceWaitlistEntryAnswer(
                $entry->publicId(),
                ServiceSummary::of($service),
                PersonSummary::of($people[$entry->person_id]),
                $this->reader->stateOf($entry, $service->offered),
                $positions[$entry->id] ?? null,
                $this->reader->offerLive($entry) ? $entry->offer_expires_at : null,
                $entry->created_at,
                $entry->ended_at,
                $entry->service_holding_id === null ? null : $holdings[$entry->service_holding_id]->publicId(),
                $managed ? $entry->offers_missed : null,
            );
        }, $entries);
    }

    /**
     * The answer for one entry.
     *
     * @param  ServiceWaitlistEntry  $entry  The entry.
     * @param  Caller  $caller  Who is calling.
     */
    public function one(ServiceWaitlistEntry $entry, Caller $caller): ServiceWaitlistEntryAnswer
    {
        return $this->of([$entry], $caller)[0];
    }
}
