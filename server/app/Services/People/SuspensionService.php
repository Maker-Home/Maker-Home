<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\HookAnnouncer;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Audit\RecordGone;
use App\Support\Database\UnionInChunks;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * Suspensions (docs/design.md MEM-10): the one place a person is suspended or reinstated, and the one
 * answer to whether they are suspended now, derived from the rows and the clock.
 *
 * Every change first reads the person's row, and the row of the person who acts, under a lock: two
 * suspensions at once take turns, and a person merged into another is not written about
 * ({@see RecordGone}). A person who is suspended is not suspended again, whatever the new reason or
 * end, so no reason is dropped unseen: the suspension that holds stays as it is (R77). A merge can still
 * bring a second one, so reinstating lifts every one that holds. Who suspends and who lifts is a person or
 * an integration key that calls alone, kept in a pair of columns of which one is set; a suspension that
 * runs out by itself names nobody who lifted it.
 */
final readonly class SuspensionService implements SuspensionRepository
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  HookAnnouncer  $hooks  Announces each change.
     * @param  ClockInterface  $clock  The time now.
     * @param  StandingPeople  $standing  Checks the people named still stand, under a lock.
     * @param  KeyColumns  $keyColumns  Writes who suspends and who lifts.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private HookAnnouncer $hooks,
        private ClockInterface $clock,
        private StandingPeople $standing,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Suspend a person from now.
     *
     * @param  Person  $person  The person.
     * @param  string  $reason  Why.
     * @param  ActedBy  $by  Who suspends them: a person, or an integration key.
     * @param  ?\DateTimeImmutable  $until  When it ends by itself; null to hold until lifted.
     *
     * @throws RecordGone When either person was merged into another.
     */
    #[\Override]
    public function suspend(Person $person, string $reason, ActedBy $by, ?\DateTimeImmutable $until = null): Suspension|Refusal
    {
        $now = $this->now();
        $ends = $until === null ? null : CarbonImmutable::instance($until)->utc();
        if ($ends !== null && $ends <= $now) {
            return StandardRefusals::invalidArgument(['until' => 'A suspension ends after it starts, which is now.']);
        }

        return $this->connections->connection()->transaction(function () use ($person, $reason, $by, $now, $ends): Suspension|Refusal {
            $this->standing->hold($person, ...self::people($by));
            if ($this->isSuspended($person)) {
                return new Refusal(RefusalCode::AlreadySuspended, 'This person is suspended already. Lift that suspension first to give a new reason or end.', 'A suspension of the person holds now, and a person is not suspended again (MEM-10, R77).');
            }
            $suspension = new Suspension([
                'person_id' => $person->id,
                'reason' => $reason,
                'starts_at' => $now,
                'ends_at' => $ends,
                ...$this->keyColumns->columns($by, 'suspensions', 'suspended'),
                ...$this->keyColumns->columns(ActedBy::system(), 'suspensions', 'lifted'),
            ]);
            $suspension->save();
            $this->hooks->announce(HookName::MembershipSuspended, ['personId' => $person->publicId()->value, 'suspensionId' => $suspension->publicId()->value]);

            return $suspension;
        });
    }

    /**
     * Lift every suspension that holds now.
     *
     * @param  Person  $person  The person.
     * @param  ActedBy  $by  Who lifts it: a person, or an integration key.
     *
     * @throws RecordGone When either person was merged into another.
     */
    #[\Override]
    public function reinstate(Person $person, ActedBy $by): bool
    {
        return $this->connections->connection()->transaction(function () use ($person, $by): bool {
            $this->standing->hold($person, ...self::people($by));
            $holding = $this->holding($person)->orderBy('id')->lockForUpdate()->get();
            if ($holding->isEmpty()) {
                return false;
            }
            $now = $this->now();
            foreach ($holding as $suspension) {
                $suspension->fill(['ends_at' => $now, ...$this->keyColumns->columns($by, 'suspensions', 'lifted')]);
                $suspension->save();
            }
            $this->hooks->announce(HookName::MembershipReinstated, ['personId' => $person->publicId()->value]);

            return true;
        });
    }

    /**
     * The suspension that holds now.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function findCurrent(Person $person): ?Suspension
    {
        return $this->holding($person)->orderByDesc('id')->first();
    }

    /**
     * The suspension that holds now of each of some people, the latest made if several do.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, Suspension> By the people's row keys.
     */
    #[\Override]
    public function getCurrentByPerson(array $people): array
    {
        if ($people === []) {
            return [];
        }
        $current = [];
        $query = self::holdingAt(Suspension::query()->whereIn('person_id', array_map(static fn (Person $person): int => $person->id, $people)), $this->now())->orderByDesc('id');
        foreach ($query->get() as $suspension) {
            $current[$suspension->person_id] ??= $suspension;
        }

        return $current;
    }

    /**
     * Whether the person is suspended now.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function isSuspended(Person $person): bool
    {
        return $this->holding($person)->exists();
    }

    /**
     * When the latest suspension that has begun began.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function getLastBeganAt(Person $person): ?CarbonImmutable
    {
        $began = Suspension::query()->where('person_id', $person->id)->where('starts_at', '<=', $this->now()->format('Y-m-d H:i:s.uP'))
            ->orderByDesc('starts_at')->first();

        return $began?->starts_at;
    }

    /**
     * Every suspension of one person, as a query.
     *
     * @param  Person  $person  The person.
     * @return Builder<Suspension>
     */
    #[\Override]
    public function queryForPerson(Person $person): Builder
    {
        return Suspension::query()->where('person_id', $person->id);
    }

    /**
     * Which of some people were suspended at a moment.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int>
     */
    #[\Override]
    public function listSuspendedAt(array $personKeys, \DateTimeImmutable $at): array
    {
        if ($personKeys === []) {
            return [];
        }
        $held = self::holdingAt(Suspension::query()->whereIn('person_id', array_values(array_unique($personKeys))), $at)->distinct()->pluck('person_id')->all();

        return array_values(array_map(static fn (mixed $personKey): int => (int) $personKey, $held));
    }

    /**
     * Which of some people were suspended at each of some moments, in one statement, or a few where they
     * are many ({@see UnionInChunks}): each moment's
     * suspensions of its people, as {@see listSuspendedAt()} reads them, joined.
     *
     * @param  list<array{personKeys: list<int>, at: \DateTimeImmutable}>  $asked  The people asked of at each moment.
     * @return list<list<int>>
     */
    #[\Override]
    public function listSuspendedAtMoments(array $asked): array
    {
        $suspended = array_fill(0, count($asked), []);
        $queries = [];
        foreach ($asked as $position => $one) {
            if ($one['personKeys'] !== []) {
                $queries[] = self::holdingAt(Suspension::query()->whereIn('person_id', array_values(array_unique($one['personKeys']))), $one['at'])->getQuery()->select('person_id')->selectRaw('?::integer as asked', [$position])->distinct();
            }
        }
        foreach (UnionInChunks::rows($queries, static fn (QueryBuilder $union): array => $union->get()->all()) as $row) {
            $suspended[(int) $row->asked][] = (int) $row->person_id;
        }

        return $suspended;
    }

    /**
     * The people suspended at a moment, as a query of their row keys.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @return Builder<Suspension>
     */
    #[\Override]
    public function querySuspendedPeopleAt(\DateTimeImmutable $at): Builder
    {
        return self::holdingAt(Suspension::query(), $at)->select('person_id');
    }

    /**
     * The person's suspensions that hold now.
     *
     * @param  Person  $person  The person.
     * @return Builder<Suspension>
     */
    private function holding(Person $person): Builder
    {
        return self::holdingAt(Suspension::query()->where('person_id', $person->id), $this->now());
    }

    /**
     * The suspensions of a query that hold at a moment: begun by then, and not ended or lifted by then,
     * the moment of their end counting as no longer held. The one predicate of being suspended.
     *
     * @param  Builder<Suspension>  $query  The suspensions to look among.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return Builder<Suspension>
     */
    private static function holdingAt(Builder $query, \DateTimeImmutable $at): Builder
    {
        $moment = $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');

        return $query->where('starts_at', '<=', $moment)
            ->where(static function (Builder $query) use ($moment): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', $moment);
            });
    }

    /**
     * The people who act, to be held beside the person acted on: the person, or none for a key.
     *
     * @param  ActedBy  $by  Who acts.
     * @return list<Person>
     */
    private static function people(ActedBy $by): array
    {
        return $by->person === null ? [] : [$by->person];
    }

    /**
     * The moment now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
