<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\PersonAges;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Affiliation;
use App\Models\People\AffiliationType;
use App\Models\People\Person;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The affiliations for a lower price (docs/design.md MEM-23, PAY-17, MEM-14): the one place an affiliation is
 * recorded, ended, listed and judged, and a merge moves the people an affiliation names.
 *
 * An affiliation records that the organization confirmed a person holds an affiliation of a type, such as student, until the day it runs
 * out, who recorded it and when; nothing of the document. It holds on a day while it is not ended and the
 * day is on or before the day it runs out. That is worked out here alone ({@see self::heldOn()}): the price
 * rule of a discount for an affiliation, the judge of a code's limits, the notice before an affiliation runs out and
 * every screen ask it, so none of them disagrees. Nothing stored says an affiliation holds. The log names an
 * affiliation by its id alone.
 */
final readonly class Affiliations
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each change. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages a person's affiliations.
     * @param  ClockInterface  $clock  The time now.
     * @param  PersonAges  $ages  Today, in the organization's days.
     * @param  LoggerInterface  $log  Says that an affiliation was recorded or ended, by its id.
     * @param  KeyColumns  $keyColumns  Writes who recorded or ended it: an admin, or an integration key.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private ClockInterface $clock,
        private PersonAges $ages,
        private LoggerInterface $log,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Today, `Y-m-d`, in the organization's days.
     */
    public function today(): string
    {
        return $this->ages->today()->format('Y-m-d');
    }

    /**
     * Whether a person holds an affiliation of a type on a day: an affiliation of theirs of that type that is not ended
     * and runs out on or after the day. The one home of the check.
     *
     * @param  int  $personKey  The person's row key.
     * @param  int  $affiliationTypeKey  The type's row key.
     * @param  string  $day  The day, `Y-m-d`.
     */
    public function heldOn(int $personKey, int $affiliationTypeKey, string $day): bool
    {
        return $this->holdersOf([$personKey], $affiliationTypeKey, $day) !== [];
    }

    /**
     * Of some people, those who hold an affiliation of a type on a day, in one read, as {@see self::heldOn()} judges one.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  int  $affiliationTypeKey  The type's row key.
     * @param  string  $day  The day, `Y-m-d`.
     * @return list<int> Their row keys.
     */
    public function holdersOf(array $personKeys, int $affiliationTypeKey, string $day): array
    {
        if ($personKeys === []) {
            return [];
        }
        $holders = self::holding(Affiliation::query(), $day)->whereIn('person_id', array_values(array_unique($personKeys)))
            ->where('affiliation_type_id', $affiliationTypeKey)->distinct()->pluck('person_id')->all();

        return array_values(array_map(static fn (mixed $key): int => (int) $key, $holders));
    }

    /**
     * Whether one affiliation holds on a day, as {@see self::heldOn()} judges a person.
     *
     * @param  Affiliation  $affiliation  The affiliation.
     * @param  string  $day  The day, `Y-m-d`.
     */
    public static function holds(Affiliation $affiliation, string $day): bool
    {
        return $affiliation->ended_at === null && substr($affiliation->runs_out_on, 0, 10) >= $day;
    }

    /**
     * Record that a person holds an affiliation of a type, until a day. The caller has its actor set, and has
     * refused a retired type, a day before today and the caller's own record.
     *
     * @param  Person  $person  Who holds it.
     * @param  AffiliationType  $type  Its type.
     * @param  string  $runsOutOn  The last day it holds, `Y-m-d`.
     * @param  ActedBy  $recordedBy  Who records it: an admin, or an integration key.
     */
    public function record(Person $person, AffiliationType $type, string $runsOutOn, ActedBy $recordedBy): Affiliation
    {
        return $this->connections->connection()->transaction(function () use ($person, $type, $runsOutOn, $recordedBy): Affiliation {
            $affiliation = new Affiliation([
                'person_id' => $person->id,
                'affiliation_type_id' => $type->id,
                'runs_out_on' => $runsOutOn,
                ...$this->keyColumns->columns($recordedBy, 'affiliations', 'recorded'),
                'recorded_at' => CarbonImmutable::instance($this->clock->now())->utc(),
            ]);
            $affiliation->save();
            $this->log->info('Affiliation recorded', ['affiliationId' => $affiliation->public_id, 'personId' => $person->public_id]);

            return $affiliation;
        });
    }

    /**
     * End an affiliation early, with a reason.
     *
     * @param  Affiliation  $affiliation  The affiliation; it is given the stored values after the change.
     * @param  string  $reason  Why.
     * @param  ActedBy  $endedBy  Who ends it: an admin, or an integration key.
     * @return Affiliation|Refusal A refusal with code `alreadyEnded` for an affiliation ended already or run out, which
     *                             stays as it is.
     */
    public function end(Affiliation $affiliation, string $reason, ActedBy $endedBy): Affiliation|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($affiliation, $reason, $endedBy): Affiliation|Refusal {
            $stored = Affiliation::query()->whereKey($affiliation->id)->lockForUpdate()->firstOrFail();
            if (! self::holds($stored, $this->today())) {
                return new Refusal(RefusalCode::AlreadyEnded, 'This affiliation has ended already.', 'The affiliation was ended already, or has run out, and stays as it is.');
            }
            $stored->fill([
                'ended_at' => CarbonImmutable::instance($this->clock->now())->utc(),
                ...$this->keyColumns->columns($endedBy, 'affiliations', 'ended'),
                'end_reason' => $reason,
            ]);
            $stored->save();
            $affiliation->setRawAttributes($stored->getAttributes(), true);
            $this->log->info('Affiliation ended', ['affiliationId' => $affiliation->public_id]);

            return $affiliation;
        });
    }

    /**
     * An affiliation of a person by its public id; null for one of another person, or none.
     *
     * @param  Person  $person  Whose.
     * @param  string  $publicId  The id as it arrived.
     */
    public function findOf(Person $person, string $publicId): ?Affiliation
    {
        return Affiliation::query()->where('public_id', $publicId)->where('person_id', $person->id)->first();
    }

    /**
     * An affiliation by its public id, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Affiliation
    {
        return Affiliation::query()->where('public_id', $publicId)->first();
    }

    /**
     * Whether any affiliation of a type is on record, ended ones included.
     *
     * @param  AffiliationType  $type  The type.
     */
    public function anyOf(AffiliationType $type): bool
    {
        return Affiliation::query()->where('affiliation_type_id', $type->id)->exists();
    }

    /**
     * One page of a person's affiliations, ended ones included, the newest first.
     *
     * @param  Person  $person  Whose.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Affiliation>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Affiliation::query()->where('person_id', $person->id)->orderByDesc('id');
        $found = $this->pager->page($query, $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return $found->withItems(array_values(array_filter($found->items, static fn (mixed $affiliation): bool => $affiliation instanceof Affiliation)));
    }

    /**
     * The affiliations that hold today and run out on or before a day, the soonest first, as the notice before an
     * affiliation runs out reads them.
     *
     * @param  string  $today  Today, `Y-m-d`.
     * @param  string  $through  The last day, `Y-m-d`.
     * @return list<Affiliation>
     */
    public function runningOutBy(string $today, string $through): array
    {
        return array_values(self::holding(Affiliation::query(), $today)->where('runs_out_on', '<=', $through)->orderBy('runs_out_on')->orderBy('id')->get()->all());
    }

    /**
     * The people some affiliations name as who recorded or ended them, in one read.
     *
     * @param  list<Affiliation>  $affiliations  The affiliations.
     * @return array<int, Person> Each person by their row key.
     */
    public function actorsOf(array $affiliations): array
    {
        $keys = [];
        foreach ($affiliations as $affiliation) {
            foreach ([$affiliation->recorded_by_person_id, $affiliation->ended_by_person_id] as $key) {
                if ($key !== null) {
                    $keys[$key] = true;
                }
            }
        }
        if ($keys === []) {
            return [];
        }
        $people = [];
        foreach (Person::query()->whereKey(array_keys($keys))->get() as $person) {
            $people[$person->id] = $person;
        }

        return $people;
    }

    /**
     * Move each affiliation that names the person a merge merges away, as who holds it, recorded it or ended it,
     * to the person kept, through the audit path (MEM-14).
     *
     * @param  PersonMerge  $merge  The merge.
     */
    public function moveReferences(PersonMerge $merge): void
    {
        foreach (Affiliation::personColumns() as $column) {
            foreach (Affiliation::query()->where($column, $merge->from->id)->orderBy('id')->get() as $affiliation) {
                $affiliation->setAttribute($column, $merge->to->id);
                $affiliation->save();
            }
        }
    }

    /**
     * A query held to the affiliations that hold on a day: not ended, and running out on or after it.
     *
     * @param  Builder<Affiliation>  $query  The query.
     * @param  string  $day  The day, `Y-m-d`.
     * @return Builder<Affiliation>
     */
    private static function holding(Builder $query, string $day): Builder
    {
        return $query->whereNull('ended_at')->where('runs_out_on', '>=', $day);
    }
}
