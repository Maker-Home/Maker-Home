<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\Services\UnitOccupancy;
use App\Enums\Memberships\Standing;
use App\Enums\Services\ServiceWaitlistEntryEnd;
use App\Enums\Services\ServiceWaitlistEntryState;
use App\Models\People\Person;
use App\Models\Services\Service;
use App\Models\Services\ServiceUnit;
use App\Models\Services\ServiceWaitlistEntry;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The waitlists of extra services as they stand (docs/design.md SVC-10): where each entry stands and its
 * position in line, worked out when asked and never stored; the units the waitlist asks of a service, which
 * are free to nobody else; how many units are free to a person; and the pages of a list. It writes nothing.
 *
 * A unit is free to the waitlist while it is neither retired nor held. The waitlist asks one unit for each
 * entry not ended whose person may take the service now, which is a person in good standing at a service
 * that is offered. Anyone else may take only the units beyond those; a person whose entry holds a live offer
 * is held back by the other live offers alone.
 */
final readonly class ServiceWaitlistReader
{
    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  UnitOccupancy  $occupancy  Which units are held.
     * @param  MembershipStandings  $standings  Whose person may take a service now.
     * @param  MembershipDays  $days  The time now.
     * @param  CursorPager  $pager  Pages a list.
     */
    public function __construct(
        private UnitOccupancy $occupancy,
        private MembershipStandings $standings,
        private MembershipDays $days,
        private CursorPager $pager,
    ) {}

    /**
     * An entry by its public id; null for none.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?ServiceWaitlistEntry
    {
        return ServiceWaitlistEntry::query()->where('public_id', $publicId)->first();
    }

    /**
     * Where an entry stands, by the first that fits: accepted or left, as it ended; closed, where its
     * service is no longer offered; offered, while its offer's time is ahead; waiting.
     *
     * @param  ServiceWaitlistEntry  $entry  The entry.
     * @param  bool  $serviceOffered  Whether its service is offered now.
     */
    public function stateOf(ServiceWaitlistEntry $entry, bool $serviceOffered): ServiceWaitlistEntryState
    {
        return match (true) {
            $entry->ended_as === ServiceWaitlistEntryEnd::Accepted => ServiceWaitlistEntryState::Accepted,
            $entry->ended_as === ServiceWaitlistEntryEnd::Left => ServiceWaitlistEntryState::Left,
            ! $serviceOffered => ServiceWaitlistEntryState::Closed,
            $this->offerLive($entry) => ServiceWaitlistEntryState::Offered,
            default => ServiceWaitlistEntryState::Waiting,
        };
    }

    /**
     * Whether an entry holds an offer whose time is ahead.
     *
     * @param  ServiceWaitlistEntry  $entry  The entry.
     */
    public function offerLive(ServiceWaitlistEntry $entry): bool
    {
        return $entry->ended_at === null && $entry->offer_expires_at !== null && $entry->offer_expires_at > $this->days->now();
    }

    /**
     * Whether the last offer an entry not ended was given ran out untaken: its time has passed, or it was
     * cleared as missed and no live offer has come since.
     *
     * @param  ServiceWaitlistEntry  $entry  The entry.
     */
    public function offerRanOut(ServiceWaitlistEntry $entry): bool
    {
        if ($entry->ended_at !== null || $this->offerLive($entry)) {
            return false;
        }

        return $entry->offer_expires_at !== null || $entry->offers_missed > 0;
    }

    /**
     * The positions in line of some entries: each one's place among the entries of its service not ended,
     * by joining; null for one ended.
     *
     * @param  list<ServiceWaitlistEntry>  $entries  The entries.
     * @return array<int, ?int> By the entries' row keys.
     */
    public function positionsOf(array $entries): array
    {
        $positions = [];
        $standing = [];
        foreach ($entries as $entry) {
            $positions[$entry->id] = null;
            if ($entry->ended_at === null) {
                $standing[$entry->service_id][] = $entry->id;
            }
        }
        foreach ($standing as $serviceKey => $keys) {
            $line = array_map('intval', ServiceWaitlistEntry::query()->where('service_id', $serviceKey)->whereNull('ended_at')->where('id', '<=', max($keys))->orderBy('id')->pluck('id')->all());
            $places = array_flip($line);
            foreach ($keys as $key) {
                $positions[$key] = isset($places[$key]) ? $places[$key] + 1 : null;
            }
        }

        return $positions;
    }

    /**
     * How many entries not ended each of some services has.
     *
     * @param  list<int>  $serviceKeys  The services' row keys.
     * @return array<int, int> By the services' row keys; a service with none is left out.
     */
    public function lengthsOf(array $serviceKeys): array
    {
        if ($serviceKeys === []) {
            return [];
        }

        return array_map(static fn (mixed $count): int => (int) $count, ServiceWaitlistEntry::query()->whereIn('service_id', $serviceKeys)->whereNull('ended_at')
            ->selectRaw('service_id, count(*) as standing')->groupBy('service_id')->pluck('standing', 'service_id')->all());
    }

    /**
     * The units the waitlists of some services ask: one for each entry not ended whose person is in good
     * standing now, at a service that is offered.
     *
     * @param  list<Service>  $services  The services.
     * @return array<int, int> By the services' row keys; a service that asks none is left out.
     */
    public function askedOf(array $services): array
    {
        $offered = [];
        foreach ($services as $service) {
            if ($service->offered && $service->numbered) {
                $offered[] = $service->id;
            }
        }
        if ($offered === []) {
            return [];
        }
        $entries = ServiceWaitlistEntry::query()->whereIn('service_id', $offered)->whereNull('ended_at')->orderBy('id')->get(['id', 'service_id', 'person_id']);
        if ($entries->isEmpty()) {
            return [];
        }
        $good = $this->inGoodStanding(array_values(array_unique(array_map(static fn (ServiceWaitlistEntry $entry): int => $entry->person_id, $entries->all()))));
        $asked = [];
        foreach ($entries as $entry) {
            if (isset($good[$entry->person_id])) {
                $asked[$entry->service_id] = ($asked[$entry->service_id] ?? 0) + 1;
            }
        }

        return $asked;
    }

    /**
     * Which of some people are in good standing now.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, true> By the row keys of those in good standing.
     */
    public function inGoodStanding(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        /** @var list<Person> $people */
        $people = array_values(Person::query()->whereIn('id', $personKeys)->orderBy('id')->get()->all());
        $good = [];
        foreach ($this->standings->peopleNow($people) as $personKey => $standing) {
            if ($standing === Standing::Good) {
                $good[$personKey] = true;
            }
        }

        return $good;
    }

    /**
     * How many units of a service are neither retired nor held; 0 for a service that hands out no
     * numbered units.
     *
     * @param  Service  $service  The service.
     */
    public function unheld(Service $service): int
    {
        if (! $service->numbered) {
            return 0;
        }
        /** @var list<ServiceUnit> $live */
        $live = array_values(ServiceUnit::query()->where('service_id', $service->id)->whereNull('retired_at')->orderBy('id')->get()->all());

        return count($live) - count($this->occupancy->heldOf($live));
    }

    /**
     * How many units of a service the live offers of its entries hold, leaving one entry out.
     *
     * @param  Service  $service  The service.
     * @param  ?ServiceWaitlistEntry  $except  An entry left out; null for none.
     */
    public function offeredUnits(Service $service, ?ServiceWaitlistEntry $except = null): int
    {
        return ServiceWaitlistEntry::query()->where('service_id', $service->id)->whereNull('ended_at')
            ->where('offer_expires_at', '>', $this->days->now()->format(self::MOMENT_FORMAT))
            ->when($except !== null, static fn (Builder $others): Builder => $others->whereKeyNot($except?->id))->count();
    }

    /**
     * How many units of a service a person may take now: for one whose entry holds a live offer, the units
     * neither retired nor held, less the other live offers; for anyone else, those less the units the
     * waitlist asks. Never below none.
     *
     * @param  Service  $service  The service.
     * @param  ?ServiceWaitlistEntry  $entry  The person's entry not ended at the service; null for none.
     */
    public function freeFor(Service $service, ?ServiceWaitlistEntry $entry): int
    {
        $unheld = $this->unheld($service);
        $held = $entry !== null && $this->offerLive($entry) ? $this->offeredUnits($service, $entry) : ($this->askedOf([$service])[$service->id] ?? 0);

        return max(0, $unheld - $held);
    }

    /**
     * The entry not ended a person holds at a service; null for none.
     *
     * @param  Service  $service  The service.
     * @param  Person  $person  The person.
     * @param  bool  $forUpdate  Whether to lock its row.
     */
    public function standingOf(Service $service, Person $person, bool $forUpdate = false): ?ServiceWaitlistEntry
    {
        $query = ServiceWaitlistEntry::query()->where('service_id', $service->id)->where('person_id', $person->id)->whereNull('ended_at');

        return ($forUpdate ? $query->lockForUpdate() : $query)->first();
    }

    /**
     * One page of the entries of a service, in line order, or of a person, newest first.
     *
     * @param  ?Service  $service  The service; null for a person's.
     * @param  ?Person  $person  The person; null for a service's.
     * @param  ?ServiceWaitlistEntryState  $state  Only entries in this state; null for all.
     * @param  PageRequest  $page  The page.
     * @return Page<ServiceWaitlistEntry>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(?Service $service, ?Person $person, ?ServiceWaitlistEntryState $state, PageRequest $page): Page|Refusal
    {
        $query = ServiceWaitlistEntry::query();
        $query = $service !== null ? $query->where('service_id', $service->id)->orderBy('id') : $query->where('person_id', $person?->id)->orderByDesc('id');
        $now = $this->days->now()->format(self::MOMENT_FORMAT);
        $closed = Service::query()->where('offered', false)->select('id');
        match ($state) {
            null => null,
            ServiceWaitlistEntryState::Accepted => $query->where('ended_as', ServiceWaitlistEntryEnd::Accepted->value),
            ServiceWaitlistEntryState::Left => $query->where('ended_as', ServiceWaitlistEntryEnd::Left->value),
            ServiceWaitlistEntryState::Closed => $query->whereNull('ended_at')->whereIn('service_id', $closed),
            ServiceWaitlistEntryState::Offered => $query->whereNull('ended_at')->whereNotIn('service_id', $closed)->where('offer_expires_at', '>', $now),
            ServiceWaitlistEntryState::Waiting => $query->whereNull('ended_at')->whereNotIn('service_id', $closed)->where(static function (Builder $waiting) use ($now): void {
                $waiting->whereNull('offer_expires_at')->orWhere('offer_expires_at', '<=', $now);
            }),
        };

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<ServiceWaitlistEntry>|Refusal */
        return $this->pager->page($paged, $page);
    }
}
