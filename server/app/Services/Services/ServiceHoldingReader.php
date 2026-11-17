<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Models\People\Person;
use App\Models\Services\Service;
use App\Models\Services\ServiceHolding;
use App\Models\Services\ServiceHoldingPeriod;
use App\Models\Services\ServiceTerm;
use App\Models\Services\ServiceUnit;
use App\Models\Services\UnitRelease;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use App\Support\Services\ServiceHoldingFacts;
use App\Support\Services\ServiceHoldingFilter;
use App\Support\Services\ServiceHoldingView;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Reads the holdings of extra services (docs/design.md SVC-4, SVC-7, SVC-8, SVC-12): one by its id, a
 * page of them, and each read whole with the facts it stands on, a page read together, one query for each
 * type of fact. It writes nothing.
 *
 * Which units are held is answered here too: a unit is held by a holding whose take was not undone and
 * whose unit was not found empty, whatever the state of its payment (SVC-8).
 */
final readonly class ServiceHoldingReader
{
    /**
     * @param  CursorPager  $pager  Pages the lists.
     * @param  MembershipDays  $days  Today, for a list by state.
     */
    public function __construct(
        private CursorPager $pager,
        private MembershipDays $days,
    ) {}

    /**
     * A holding by its public id, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?ServiceHolding
    {
        return ServiceHolding::query()->where('public_id', $publicId)->first();
    }

    /**
     * Each holding read whole, in the order given.
     *
     * @param  list<ServiceHolding>  $holdings  The holdings.
     * @return list<ServiceHoldingView>
     */
    public function views(array $holdings): array
    {
        if ($holdings === []) {
            return [];
        }
        $keys = array_map(static fn (ServiceHolding $holding): int => $holding->id, $holdings);
        /** @var array<int, Service> $services */
        $services = Service::query()->whereIn('id', array_unique(array_map(static fn (ServiceHolding $holding): int => $holding->service_id, $holdings)))->get()->keyBy('id')->all();
        /** @var array<int, ServiceTerm> $terms */
        $terms = ServiceTerm::query()->whereIn('id', array_unique(array_map(static fn (ServiceHolding $holding): int => $holding->service_term_id, $holdings)))->get()->keyBy('id')->all();
        $unitKeys = array_values(array_filter(array_map(static fn (ServiceHolding $holding): ?int => $holding->service_unit_id, $holdings), static fn (?int $key): bool => $key !== null));
        /** @var array<int, ServiceUnit> $units */
        $units = $unitKeys === [] ? [] : ServiceUnit::query()->whereIn('id', $unitKeys)->get()->keyBy('id')->all();
        $personKeys = array_unique([...array_map(static fn (ServiceHolding $holding): int => $holding->holder_person_id, $holdings), ...array_map(static fn (ServiceHolding $holding): int => $holding->payer_person_id, $holdings)]);
        /** @var array<int, Person> $people */
        $people = Person::query()->whereIn('id', $personKeys)->get()->keyBy('id')->all();
        $paidThrough = $this->paidThroughOf($keys);
        /** @var array<int, UnitRelease> $releases */
        $releases = UnitRelease::query()->whereIn('service_holding_id', $keys)->get()->keyBy('service_holding_id')->all();

        return array_map(static function (ServiceHolding $holding) use ($services, $terms, $units, $people, $paidThrough, $releases): ServiceHoldingView {
            $service = $services[$holding->service_id];
            $release = $releases[$holding->id] ?? null;

            return new ServiceHoldingView(
                $holding,
                $service,
                $terms[$holding->service_term_id],
                $holding->service_unit_id === null ? null : $units[$holding->service_unit_id],
                $people[$holding->holder_person_id],
                $people[$holding->payer_person_id],
                new ServiceHoldingFacts($holding->isUndone(), $holding->ending_asked_at !== null, $release !== null, $paidThrough[$holding->id] ?? null, $service->graceDays()),
                $release,
            );
        }, $holdings);
    }

    /**
     * One holding read whole.
     *
     * @param  ServiceHolding  $holding  The holding.
     */
    public function view(ServiceHolding $holding): ServiceHoldingView
    {
        return $this->views([$holding])[0];
    }

    /**
     * The last paid day of each holding.
     *
     * @param  list<int>  $holdingKeys  The holdings' row keys.
     * @return array<int, string> `Y-m-d`, by the holdings' row keys; a holding with nothing paid is left out.
     */
    public function paidThroughOf(array $holdingKeys): array
    {
        if ($holdingKeys === []) {
            return [];
        }
        $paid = [];
        foreach (ServiceHoldingPeriod::query()->whereIn('service_holding_id', $holdingKeys)->groupBy('service_holding_id')->selectRaw('service_holding_id, max(ends_on) as paid_through')->toBase()->get() as $row) {
            $paid[(int) $row->service_holding_id] = (string) $row->paid_through;
        }

        return $paid;
    }

    /**
     * Which of some units are held: taken by a holding whose take was not undone and whose unit was not
     * found empty.
     *
     * @param  list<int>  $unitKeys  The units' row keys.
     * @return list<int> The row keys of those held.
     */
    public function heldUnitKeys(array $unitKeys): array
    {
        if ($unitKeys === []) {
            return [];
        }

        return array_values(array_unique(array_map('intval', $this->holding()->whereIn('service_unit_id', $unitKeys)->pluck('service_unit_id')->all())));
    }

    /**
     * The holdings that hold a unit now, of some holders or of everyone, the oldest first: those whose
     * unit is still to be found empty, whatever became of the holding (MEM-19).
     *
     * @param  ?list<int>  $holderKeys  The holders' row keys; null for every holder.
     * @return list<ServiceHolding>
     */
    public function holdingUnits(?array $holderKeys): array
    {
        $query = $this->holding();
        if ($holderKeys !== null) {
            $query->whereIn('holder_person_id', $holderKeys);
        }

        return array_values($query->orderBy('id')->get()->all());
    }

    /**
     * The holding that holds a unit now; null where none does.
     *
     * @param  ServiceUnit  $unit  The unit.
     */
    public function holdingOfUnit(ServiceUnit $unit): ?ServiceHolding
    {
        return $this->holding()->where('service_unit_id', $unit->id)->orderByDesc('id')->first();
    }

    /**
     * One page of the holdings a filter keeps, the oldest first. Where a holding stands is derived, so the
     * holdings are kept to the filter as their facts are read, and the page is cut from those kept.
     *
     * @param  ServiceHoldingFilter  $filter  What to keep to.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<ServiceHolding>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(ServiceHoldingFilter $filter, PageRequest $page): Page|Refusal
    {
        $query = ServiceHolding::query()->orderBy('id');
        if ($filter->serviceKey !== null) {
            $query->where('service_id', $filter->serviceKey);
        }
        if ($filter->holderKey !== null) {
            $query->where('holder_person_id', $filter->holderKey);
        }
        if ($filter->state !== null || $filter->expiringBefore !== null) {
            $today = $this->days->today();
            $kept = [];
            foreach ((clone $query)->get()->chunk(200) as $chunk) {
                /** @var list<ServiceHolding> $holdings */
                $holdings = array_values($chunk->all());
                foreach ($this->views($holdings) as $view) {
                    if ($filter->keeps($view, $today)) {
                        $kept[] = $view->holding->id;
                    }
                }
            }
            $query->whereIn('id', $kept);
        }

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<ServiceHolding>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * The holdings that hold their unit: not undone and not found empty.
     *
     * @return Builder<ServiceHolding>
     */
    private function holding(): Builder
    {
        return ServiceHolding::query()
            ->whereNotNull('service_unit_id')
            ->whereNull('undone_at')
            ->whereNotIn('id', UnitRelease::query()->select('service_holding_id'));
    }
}
