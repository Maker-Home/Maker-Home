<?php

declare(strict_types=1);

namespace App\Services\Services\Reports;

use App\Models\People\Person;
use App\Models\Services\Service;
use App\Models\Services\ServiceHolding;
use App\Models\Services\ServiceHoldingPeriod;
use App\Models\Services\ServiceTerm;
use App\Models\Services\ServiceUnit;
use App\Models\Services\UnitRelease;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\MembershipFacts;
use App\Support\Services\ServiceHoldingFacts;
use App\Support\Services\ServiceHoldingView;

/**
 * The holdings of extra services as they were on file at a moment, for the storage reports (docs/design.md
 * SVC-7, REP-2, P6): each holding recorded by then, read whole with the facts recorded by then, so that a
 * run for a past day gives what was true at that day's end. A take undone, an ending asked for, a paid span
 * and the confirming that a unit was found empty each count from the moment they were recorded.
 *
 * Two things are read as they are now, since their earlier values are not kept with the day they changed:
 * a service's grace, and the names and numbers a service and a unit carry. It writes nothing.
 */
final readonly class ServiceHoldingsAt
{
    /** How many holdings are read together. */
    private const int CHUNK = 500;

    /**
     * @param  MembershipDays  $days  The day a moment falls on.
     */
    public function __construct(private MembershipDays $days) {}

    /**
     * The holdings on file at a moment, the oldest first, read whole in chunks.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  bool  $withUnitOnly  Whether to keep to the holdings that hand out a numbered unit.
     * @return \Generator<int, list<ServiceHoldingView>>
     */
    public function chunks(\DateTimeImmutable $at, bool $withUnitOnly): \Generator
    {
        $query = ServiceHolding::query()->where('created_at', '<=', self::text($at))->orderBy('id');
        if ($withUnitOnly) {
            $query->whereNotNull('service_unit_id');
        }
        foreach ($query->lazy(self::CHUNK)->chunk(self::CHUNK) as $chunk) {
            /** @var list<ServiceHolding> $holdings */
            $holdings = array_values($chunk->all());
            yield $this->views($holdings, $at);
        }
    }

    /**
     * The first day a holding that occupies its unit unpaid stood expired or ended, `Y-m-d`: for one
     * expired, the day after its grace ran out; for one whose ending was asked for, the later of the day
     * after its last paid day and the day ending it was asked for.
     *
     * @param  ServiceHoldingView  $view  The holding, read at the moment.
     */
    public function overSince(ServiceHoldingView $view): string
    {
        $paidThrough = $view->facts->paidThrough;
        $asked = $view->holding->ending_asked_at;
        if (! $view->facts->endingAsked || $asked === null) {
            return MembershipFacts::addDays((string) $paidThrough, $view->facts->graceDays + 1);
        }
        $askedOn = $this->days->dayOf($asked);
        if ($paidThrough === null) {
            return $askedOn;
        }

        return max(MembershipFacts::addDays($paidThrough, 1), $askedOn);
    }

    /**
     * Each holding read whole with what was recorded of it by a moment, in the order given.
     *
     * @param  list<ServiceHolding>  $holdings  The holdings.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<ServiceHoldingView>
     */
    private function views(array $holdings, \DateTimeImmutable $at): array
    {
        if ($holdings === []) {
            return [];
        }
        $moment = self::text($at);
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
        $paidThrough = [];
        foreach (ServiceHoldingPeriod::query()->whereIn('service_holding_id', $keys)->where('created_at', '<=', $moment)->groupBy('service_holding_id')->selectRaw('service_holding_id, max(ends_on) as paid_through')->toBase()->get() as $row) {
            $paidThrough[(int) $row->service_holding_id] = (string) $row->paid_through;
        }
        /** @var array<int, UnitRelease> $releases */
        $releases = UnitRelease::query()->whereIn('service_holding_id', $keys)->where('confirmed_at', '<=', $moment)->get()->keyBy('service_holding_id')->all();

        return array_map(static function (ServiceHolding $holding) use ($at, $services, $terms, $units, $people, $paidThrough, $releases): ServiceHoldingView {
            $service = $services[$holding->service_id];
            $release = $releases[$holding->id] ?? null;
            $undone = $holding->undone_at !== null && $holding->undone_at <= $at;
            $endingAsked = $holding->ending_asked_at !== null && $holding->ending_asked_at <= $at;

            return new ServiceHoldingView(
                $holding,
                $service,
                $terms[$holding->service_term_id],
                $holding->service_unit_id === null ? null : $units[$holding->service_unit_id],
                $people[$holding->holder_person_id],
                $people[$holding->payer_person_id],
                new ServiceHoldingFacts($undone, $endingAsked, $release !== null, $paidThrough[$holding->id] ?? null, $service->graceDays()),
                $release,
            );
        }, $holdings);
    }

    /**
     * A moment as the database compares it, with its microseconds and its offset.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private static function text(\DateTimeImmutable $at): string
    {
        return $at->format('Y-m-d H:i:s.uP');
    }
}
