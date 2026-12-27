<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonAges;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Memberships\PlanFields;
use App\Models\People\Household;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\Ledger;
use App\Support\ActedBy;
use App\Support\Audit\RecordGone;
use App\Support\Database\UnionInChunks;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * Households (MEM-2, MEM-17): the one place one is made or its people change. The payer
 * is always one of its people; a person is in at most one household at a time, which the database holds
 * too. Each place is kept with its first day and its last: a person who joins has today as their first
 * day, or an earlier day an import gives for a household it brings with its past (MEM-17), and one who
 * leaves keeps their place with today as its last, so who was in a household on any day can be answered.
 * A household whose payer is the only one left in it can be closed, the payer's place with it. Days are
 * the organization's, as {@see PersonAges} counts them.
 *
 * Every change decides inside its transaction, from what is stored, never from the models it was
 * handed: it reads the person's row under a lock first (so a person merged into another is not written
 * about, {@see RecordGone}, and two changes of one person take turns), then, for a change that touches
 * who pays, the household's row `FOR UPDATE`, so taking the payer out and naming a new one cannot cross.
 * People are locked before the household, the order a merge takes them in.
 */
final readonly class HouseholdService implements HouseholdRepository
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  UnmergedPeople  $standing  Checks the person still stands, under a lock.
     * @param  PersonAges  $ages  Today, in the organization's days.
     * @param  ClockInterface  $clock  When a link was asked for.
     * @param  Ledger  $ledger  Each payer's ledger lock, which a change of payer takes.
     * @param  KeyColumns  $keyColumns  Writes who added a person to a plan.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private UnmergedPeople $standing,
        private PersonAges $ages,
        private ClockInterface $clock,
        private Ledger $ledger,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Make a household of one.
     *
     * @param  Person  $payer  Who pays.
     * @param  ?string  $startDate  The first day of the payer's place; null for today.
     *
     * @throws RecordGone When the payer was merged into another person.
     */
    #[\Override]
    public function create(Person $payer, ?string $startDate = null): Household|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($payer, $startDate): Household|Refusal {
            $this->standing->hold($payer);
            if ($this->membership($payer) !== null) {
                return $this->inAnother();
            }
            $household = new Household(['payer_person_id' => $payer->id]);
            $household->save();
            $this->place($household, $payer, $startDate);

            return $household;
        });
    }

    /**
     * Add a person.
     *
     * @param  ?string  $startDate  The first day of their place; null for today.
     *
     * @throws RecordGone When the person was merged into another.
     */
    #[\Override]
    public function add(Household $household, Person $person, ?string $startDate = null): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($household, $person, $startDate): true|Refusal {
            $this->standing->hold($person);
            $membership = $this->membership($person);
            if ($membership !== null) {
                return $membership->household_id === $household->id ? true : $this->inAnother();
            }
            $full = $this->fullRefusal($household);
            if ($full !== null) {
                return $full;
            }
            $this->place($household, $person, $startDate);

            return true;
        });
    }

    /**
     * Give a person a place on a plan's household, as its payer added them.
     *
     * @param  int  $ageBand  The age the band they were added as starts at.
     * @param  ActedBy  $by  Who added them: a person, or an integration key.
     *
     * @throws RecordGone When the person was merged into another.
     */
    #[\Override]
    public function addToPlan(Household $household, Person $person, int $ageBand, ActedBy $by): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($household, $person, $ageBand, $by): true|Refusal {
            $this->standing->hold($person);
            if ($this->membership($person) !== null) {
                return $this->inAnother();
            }
            $full = $this->fullRefusal($household);
            if ($full !== null) {
                return $full;
            }
            $this->place($household, $person, null, $ageBand, $by);

            return true;
        });
    }

    /**
     * Note the first time a link to set up a person's sign-in was asked for.
     */
    #[\Override]
    public function noteLinkAsked(Household $household, Person $person): void
    {
        $this->connections->connection()->transaction(function () use ($household, $person): void {
            $place = HouseholdMember::query()->where('household_id', $household->id)->where('person_id', $person->id)->whereNull('last_day')->lockForUpdate()->first();
            if ($place === null || $place->link_asked_at !== null) {
                return;
            }
            $place->link_asked_at = CarbonImmutable::instance($this->clock->now())->utc();
            $place->save();
        });
    }

    /**
     * The places held now in each of some households.
     *
     * @param  list<int>  $householdKeys  The households' row keys.
     * @return array<int, list<HouseholdMember>>
     */
    #[\Override]
    public function getMembersByHousehold(array $householdKeys): array
    {
        $places = array_fill_keys($householdKeys, []);
        if ($householdKeys === []) {
            return $places;
        }
        foreach (HouseholdMember::query()->whereIn('household_id', $householdKeys)->whereNull('last_day')->orderBy('first_day')->orderBy('id')->get() as $place) {
            $places[$place->household_id][] = $place;
        }

        return $places;
    }

    /**
     * The place a person holds now.
     */
    #[\Override]
    public function findMember(Person $person): ?HouseholdMember
    {
        return $this->membership($person);
    }

    /**
     * Take a person out.
     *
     * @throws RecordGone When the person was merged into another.
     */
    #[\Override]
    public function remove(Household $household, Person $person): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($household, $person): true|Refusal {
            $this->standing->hold($person);
            $stored = $this->locked($household);
            $membership = $this->membership($person);
            if ($membership === null || $membership->household_id !== $stored->id) {
                return $this->notIn();
            }
            if ($stored->payer_person_id === $person->id) {
                return new Refusal(RefusalCode::StillDependedOn, 'The payer stays in the household until someone else pays for it.', 'The payer of a household is replaced before they leave it.');
            }
            $membership->last_day = $this->today();
            $membership->save();

            return true;
        });
    }

    /**
     * Close a household whose only person is its payer.
     *
     * @throws RecordGone When the household or its payer is not stored, or the payer was merged into another person.
     */
    #[\Override]
    public function close(Household $household): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($household): true|Refusal {
            $this->standing->hold($this->getPayer($household));
            $stored = $this->locked($household);
            $places = HouseholdMember::query()->where('household_id', $stored->id)->whereNull('last_day')->get();
            if ($places->contains(static fn (HouseholdMember $place): bool => $place->person_id !== $stored->payer_person_id)) {
                return new Refusal(RefusalCode::StillDependedOn, 'The household still holds people beside its payer.', 'A household is closed only once its payer is the only person in it.');
            }
            foreach ($places as $place) {
                $place->last_day = max($this->today(), $place->first_day);
                $place->save();
            }

            return true;
        });
    }

    /**
     * Make another of its people the payer. Nothing of the ledger is written: an invoice of the household
     * that still owes passes to the new payer, and one that money paid stays with whoever paid it, as it
     * is read (MEM-2). Both payers' ledger locks are taken first, the lower row key first, the ledger's one
     * order ({@see Ledger}), then the new payer's row and the former payer's, then the household's row, so a
     * write of either payer's rows lands wholly before the change or wholly after it.
     *
     * @param  Household  $household  The household; its payer is updated on the model too.
     * @param  Person  $payer  The new payer.
     *
     * @throws RecordGone When the new payer was merged into another person.
     * @throws \RuntimeException When a write of either payer's ledger rows holds its lock past the wait.
     */
    #[\Override]
    public function changePayer(Household $household, Person $payer): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($household, $payer): true|Refusal {
            // The order every write that touches a household's payer and the ledger keeps: the payers' ledger
            // locks, then the people's rows, then the household's row, as an assignment of a family plan
            // takes them (MembershipService::assignToPay()). A payment of either payer and a merge of them,
            // which take those ledger locks first too, wait at them. The payer read again under the
            // household's lock is the one read here, but where another change of payer landed between.
            $read = Household::query()->whereKey($household->id)->value('payer_person_id');
            $former = is_int($read) ? Person::query()->whereKey($read)->first() : null;
            $this->ledger->lockLedgersOf([], [$payer->id, ...($former === null ? [] : [$former->id])]);
            $this->standing->hold($payer, ...($former === null ? [] : [$former]));
            $stored = $this->locked($household);
            $this->ledger->lockLedgersOf([], [$payer->id, $stored->payer_person_id, ...($former === null ? [] : [$former->id])]);
            $membership = $this->membership($payer);
            if ($membership === null || $membership->household_id !== $stored->id) {
                return $this->notIn();
            }
            $stored->payer_person_id = $payer->id;
            $stored->save();
            $household->setRawAttributes($stored->getAttributes(), true);

            return true;
        });
    }

    /**
     * A household by public id.
     */
    #[\Override]
    public function find(string $publicId): ?Household
    {
        if (PublicId::fromText($publicId) instanceof Refusal) {
            return null;
        }

        return Household::query()->where('public_id', $publicId)->first();
    }

    /**
     * The household a person is in.
     */
    #[\Override]
    public function findForPerson(Person $person): ?Household
    {
        $membership = $this->membership($person);

        return $membership === null ? null : Household::query()->whereKey($membership->household_id)->first();
    }

    /**
     * The household each of some people is in, in two reads: their places that have not ended, and the
     * households.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, Household> By the people's row keys.
     */
    #[\Override]
    public function getByPerson(array $people): array
    {
        if ($people === []) {
            return [];
        }
        $places = [];
        foreach (HouseholdMember::query()->whereIn('person_id', array_map(static fn (Person $person): int => $person->id, $people))->whereNull('last_day')->orderBy('id')->get() as $place) {
            $places[$place->person_id] ??= $place->household_id;
        }
        if ($places === []) {
            return [];
        }
        $households = Household::query()->whereKey(array_values(array_unique($places)))->get()->keyBy('id')->all();
        $of = [];
        foreach ($places as $personKey => $householdKey) {
            if (isset($households[$householdKey])) {
                $of[$personKey] = $households[$householdKey];
            }
        }

        return $of;
    }

    /**
     * Who pays.
     */
    #[\Override]
    public function getPayer(Household $household): Person
    {
        return Person::query()->whereKey($household->payer_person_id)->firstOrFail();
    }

    /**
     * Who pays for each of some households, in one statement, as {@see getPayer()} reads one.
     *
     * @param  list<Household>  $households  The households.
     * @return array<int, Person> By the households' row keys; a household whose payer is not on file is left out.
     */
    #[\Override]
    public function getPayersByHousehold(array $households): array
    {
        if ($households === []) {
            return [];
        }
        $people = Person::query()->whereIn('id', array_values(array_unique(array_map(static fn (Household $household): int => $household->payer_person_id, $households))))->get()->keyBy('id');
        $payers = [];
        foreach ($households as $household) {
            $payer = $people->get($household->payer_person_id);
            if ($payer instanceof Person) {
                $payers[$household->id] = $payer;
            }
        }

        return $payers;
    }

    /**
     * Everyone in it.
     *
     * @return list<Person>
     */
    #[\Override]
    public function getPeople(Household $household): array
    {
        $ids = HouseholdMember::query()->where('household_id', $household->id)->whereNull('last_day')->pluck('person_id')->all();

        return array_values(Person::query()->whereKey($ids)->orderBy('display_name')->orderBy('id')->get()->all());
    }

    /**
     * Everyone who was in it on a day.
     *
     * @param  string  $date  The day, `Y-m-d`.
     * @return list<Person>
     */
    #[\Override]
    public function getPeopleOnDate(Household $household, string $date): array
    {
        $ids = self::placesOn($date)->where('household_id', $household->id)->pluck('person_id')->all();

        return array_values(Person::query()->whereKey($ids)->orderBy('display_name')->orderBy('id')->get()->all());
    }

    /**
     * The households each of some people was in on a day, by the people's row keys.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  string  $date  The day, `Y-m-d`.
     * @return array<int, list<int>>
     */
    #[\Override]
    public function getHouseholdKeysOnDate(array $personKeys, string $date): array
    {
        $keys = array_fill_keys($personKeys, []);
        if ($personKeys === []) {
            return $keys;
        }
        foreach (self::placesOn($date)->whereIn('person_id', $personKeys)->orderBy('household_id')->get(['person_id', 'household_id']) as $place) {
            $keys[$place->person_id][] = $place->household_id;
        }

        return $keys;
    }

    /**
     * The day each of some people first had a place in each household, by a day.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  string  $date  The day, `Y-m-d`.
     * @return array<int, array<int, string>>
     */
    #[\Override]
    public function getMemberSinceDates(array $personKeys, string $date): array
    {
        $began = [];
        if ($personKeys === []) {
            return $began;
        }
        foreach (HouseholdMember::query()->whereIn('person_id', $personKeys)->where('first_day', '<=', $date)->orderBy('first_day')->get(['person_id', 'household_id', 'first_day']) as $place) {
            $began[$place->person_id][$place->household_id] ??= $place->first_day;
        }

        return $began;
    }

    /**
     * The households each of some people was in on each of some days, in one statement: the places of
     * each day's people on that day, as {@see getHouseholdKeysOnDate()} reads them, joined.
     *
     * @param  list<array{personKeys: list<int>, day: string}>  $asked  The people asked of on each day, `Y-m-d`.
     * @return list<array<int, list<int>>>
     */
    #[\Override]
    public function getHouseholdKeysOnDates(array $asked): array
    {
        $keys = array_map(static fn (array $one): array => array_fill_keys($one['personKeys'], []), $asked);
        foreach (self::eachAsked($asked, static fn (string $day): Builder => self::placesOn($day), ['person_id', 'household_id'], 'household_id') as $place) {
            $keys[(int) $place->asked][(int) $place->person_id][] = (int) $place->household_id;
        }

        return $keys;
    }

    /**
     * The day each of some people first had a place in each household by each of some days, in one
     * statement: the places of each day's people begun by that day, as {@see getMemberSinceDates()} reads them,
     * joined.
     *
     * @param  list<array{personKeys: list<int>, day: string}>  $asked  The people asked of by each day, `Y-m-d`.
     * @return list<array<int, array<int, string>>>
     */
    #[\Override]
    public function getMemberSinceDatesOnDates(array $asked): array
    {
        $began = array_fill(0, count($asked), []);
        foreach (self::eachAsked($asked, static fn (string $day): Builder => HouseholdMember::query()->where('first_day', '<=', $day), ['person_id', 'household_id', 'first_day'], 'first_day') as $place) {
            $began[(int) $place->asked][(int) $place->person_id][(int) $place->household_id] ??= (string) $place->first_day;
        }

        return $began;
    }

    /**
     * The rows of places that a query made for each day answers for that day's people, every day's in one
     * statement, or a few where they are many ({@see UnionInChunks}), each row with the position of what it
     * answers: `asked`.
     *
     * @param  list<array{personKeys: list<int>, day: string}>  $asked  The people asked of on each day.
     * @param  \Closure(string): Builder<HouseholdMember>  $placesOf  The places that count on a day.
     * @param  list<string>  $columns  The columns read.
     * @param  string  $orderBy  The column each day's rows are in the order of.
     * @return list<\stdClass>
     */
    private static function eachAsked(array $asked, \Closure $placesOf, array $columns, string $orderBy): array
    {
        $queries = [];
        foreach ($asked as $position => $one) {
            if ($one['personKeys'] !== []) {
                $queries[] = $placesOf($one['day'])->getQuery()->whereIn('person_id', $one['personKeys'])->select($columns)->selectRaw('?::integer as asked', [$position]);
            }
        }

        return UnionInChunks::rows($queries, static fn (QueryBuilder $union): array => $union->newQuery()->fromSub($union, 'places')->orderBy('asked')->orderBy($orderBy)->get()->all());
    }

    /**
     * The households a person was in on a day.
     *
     * @param  string  $date  The day, `Y-m-d`.
     * @return list<Household>
     */
    #[\Override]
    public function getForPersonOnDate(Person $person, string $date): array
    {
        $ids = self::placesOn($date)->where('person_id', $person->id)->pluck('household_id')->all();

        return array_values(Household::query()->whereKey($ids)->orderBy('id')->get()->all());
    }

    /**
     * The household's stored row, locked until the transaction ends.
     *
     * @param  Household  $household  The household as the caller holds it.
     *
     * @throws RecordGone When it is not stored.
     */
    private function locked(Household $household): Household
    {
        $stored = Household::query()->whereKey($household->id)->lockForUpdate()->first();
        if ($stored === null) {
            throw new RecordGone('The household is not stored.');
        }

        return $stored;
    }

    /**
     * Why a household takes nobody more: it holds as many people as a plan covers at most. Its row is taken for
     * update first, after the person's, so two people added at once are counted one after the other.
     *
     * @param  Household  $household  The household.
     *
     * @throws RecordGone When it is not stored.
     */
    private function fullRefusal(Household $household): ?Refusal
    {
        $this->locked($household);
        if (HouseholdMember::query()->where('household_id', $household->id)->whereNull('last_day')->count() < PlanFields::MOST_PEOPLE_COVERED) {
            return null;
        }

        return new Refusal(RefusalCode::InvalidArgument, 'A household can have at most '.PlanFields::MOST_PEOPLE_COVERED.' people. Take someone out before you add another.', 'The household holds '.PlanFields::MOST_PEOPLE_COVERED.' people, the most a plan covers.');
    }

    /**
     * The person's place in a household, if they have one.
     */
    private function membership(Person $person): ?HouseholdMember
    {
        return HouseholdMember::query()->where('person_id', $person->id)->whereNull('last_day')->first();
    }

    /**
     * Give a person a place in a household from a day: today unless an earlier day is given, and never
     * before the last day of their last place, so no two places of theirs overlap but on the day they move.
     *
     * @param  ?string  $firstDay  The first day, `Y-m-d`; null for today.
     * @param  ?int  $ageBand  The age the band starts at that a payer added them as; null for a place given otherwise.
     * @param  ?ActedBy  $by  Who added them to a plan, a person or an integration key; the system for a place given otherwise.
     */
    private function place(Household $household, Person $person, ?string $firstDay = null, ?int $ageBand = null, ?ActedBy $by = null): void
    {
        $today = $this->today();
        $day = $firstDay === null ? $today : min($firstDay, $today);
        $lastLeft = HouseholdMember::query()->where('person_id', $person->id)->whereNotNull('last_day')->max('last_day');
        if (is_string($lastLeft) && $lastLeft > $day) {
            $day = $lastLeft;
        }
        (new HouseholdMember(['household_id' => $household->id, 'person_id' => $person->id, 'first_day' => $day, 'last_day' => null, 'added_as_age_band' => $ageBand, ...$this->keyColumns->columns($by ?? ActedBy::system(), 'household_members', 'added')]))->save();
    }

    /**
     * The places held on a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @return Builder<HouseholdMember>
     */
    private static function placesOn(string $day): Builder
    {
        return HouseholdMember::query()->where('first_day', '<=', $day)
            ->where(static function (Builder $query) use ($day): void {
                $query->whereNull('last_day')->orWhere('last_day', '>=', $day);
            });
    }

    /**
     * Today, `Y-m-d`.
     */
    private function today(): string
    {
        return $this->ages->today()->format('Y-m-d');
    }

    /**
     * The refusal for a person who is in another household.
     */
    private function inAnother(): Refusal
    {
        return new Refusal(RefusalCode::HouseholdConflict, 'That person is already paid for in another household.', 'A person is in at most one household; they leave the other first.');
    }

    /**
     * The refusal for a person who is not in the household.
     */
    private function notIn(): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, 'That person is not in this household.', 'The person named is not one of the household\'s people.');
    }
}
