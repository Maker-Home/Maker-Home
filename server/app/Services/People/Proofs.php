<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\PersonAges;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\People\Proof;
use App\Models\People\ProofType;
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
 * The proofs for a lower price (docs/design.md MEM-23, PAY-17, MEM-14): the one place a proof is
 * recorded, ended, listed and judged, and a merge moves the people a proof names.
 *
 * A proof records that a person showed a proof of a type, such as a student ID, until the day it runs
 * out, who recorded it and when; nothing of the document. It holds on a day while it is not ended and the
 * day is on or before the day it runs out. That is worked out here alone ({@see self::heldOn()}): the price
 * rule of a discount for holders, the judge of a code's limits, the notice before a proof runs out and
 * every screen ask it, so none of them disagrees. Nothing stored says a proof holds. The log names a
 * proof by its id alone.
 */
final readonly class Proofs
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each change. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages a person's proofs.
     * @param  ClockInterface  $clock  The time now.
     * @param  PersonAges  $ages  Today, in the organization's days.
     * @param  LoggerInterface  $log  Says that a proof was recorded or ended, by its id.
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
     * Whether a person holds a proof of a type on a day: a proof of theirs of that type that is not ended
     * and runs out on or after the day. The one home of the check.
     *
     * @param  int  $personKey  The person's row key.
     * @param  int  $proofTypeKey  The type's row key.
     * @param  string  $day  The day, `Y-m-d`.
     */
    public function heldOn(int $personKey, int $proofTypeKey, string $day): bool
    {
        return $this->holdersOf([$personKey], $proofTypeKey, $day) !== [];
    }

    /**
     * Of some people, those who hold a proof of a type on a day, in one read, as {@see self::heldOn()} judges one.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  int  $proofTypeKey  The type's row key.
     * @param  string  $day  The day, `Y-m-d`.
     * @return list<int> Their row keys.
     */
    public function holdersOf(array $personKeys, int $proofTypeKey, string $day): array
    {
        if ($personKeys === []) {
            return [];
        }
        $holders = self::holding(Proof::query(), $day)->whereIn('person_id', array_values(array_unique($personKeys)))
            ->where('proof_type_id', $proofTypeKey)->distinct()->pluck('person_id')->all();

        return array_values(array_map(static fn (mixed $key): int => (int) $key, $holders));
    }

    /**
     * Whether one proof holds on a day, as {@see self::heldOn()} judges a person.
     *
     * @param  Proof  $proof  The proof.
     * @param  string  $day  The day, `Y-m-d`.
     */
    public static function holds(Proof $proof, string $day): bool
    {
        return $proof->ended_at === null && substr($proof->runs_out_on, 0, 10) >= $day;
    }

    /**
     * Record that a person showed a proof of a type, until a day. The caller has its actor set, and has
     * refused a retired type, a day before today and the caller's own record.
     *
     * @param  Person  $person  Who showed it.
     * @param  ProofType  $type  Its type.
     * @param  string  $runsOutOn  The last day it holds, `Y-m-d`.
     * @param  ActedBy  $recordedBy  Who records it: an admin, or an integration key.
     */
    public function record(Person $person, ProofType $type, string $runsOutOn, ActedBy $recordedBy): Proof
    {
        return $this->connections->connection()->transaction(function () use ($person, $type, $runsOutOn, $recordedBy): Proof {
            $proof = new Proof([
                'person_id' => $person->id,
                'proof_type_id' => $type->id,
                'runs_out_on' => $runsOutOn,
                ...$this->keyColumns->columns($recordedBy, 'proofs', 'recorded'),
                'recorded_at' => CarbonImmutable::instance($this->clock->now())->utc(),
            ]);
            $proof->save();
            $this->log->info('Proof recorded', ['proofId' => $proof->public_id, 'personId' => $person->public_id]);

            return $proof;
        });
    }

    /**
     * End a proof early, with a reason.
     *
     * @param  Proof  $proof  The proof; it is given the stored values after the change.
     * @param  string  $reason  Why.
     * @param  ActedBy  $endedBy  Who ends it: an admin, or an integration key.
     * @return Proof|Refusal A refusal with code `alreadyEnded` for a proof ended already or run out, which
     *                       stays as it is.
     */
    public function end(Proof $proof, string $reason, ActedBy $endedBy): Proof|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($proof, $reason, $endedBy): Proof|Refusal {
            $stored = Proof::query()->whereKey($proof->id)->lockForUpdate()->firstOrFail();
            if (! self::holds($stored, $this->today())) {
                return new Refusal(RefusalCode::AlreadyEnded, 'This proof has ended already.', 'The proof was ended already, or has run out, and stays as it is.');
            }
            $stored->fill([
                'ended_at' => CarbonImmutable::instance($this->clock->now())->utc(),
                ...$this->keyColumns->columns($endedBy, 'proofs', 'ended'),
                'end_reason' => $reason,
            ]);
            $stored->save();
            $proof->setRawAttributes($stored->getAttributes(), true);
            $this->log->info('Proof ended', ['proofId' => $proof->public_id]);

            return $proof;
        });
    }

    /**
     * A proof of a person by its public id; null for one of another person, or none.
     *
     * @param  Person  $person  Whose.
     * @param  string  $publicId  The id as it arrived.
     */
    public function findOf(Person $person, string $publicId): ?Proof
    {
        return Proof::query()->where('public_id', $publicId)->where('person_id', $person->id)->first();
    }

    /**
     * A proof by its public id, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Proof
    {
        return Proof::query()->where('public_id', $publicId)->first();
    }

    /**
     * Whether any proof of a type is on record, ended ones included.
     *
     * @param  ProofType  $type  The type.
     */
    public function anyOf(ProofType $type): bool
    {
        return Proof::query()->where('proof_type_id', $type->id)->exists();
    }

    /**
     * One page of a person's proofs, ended ones included, the newest first.
     *
     * @param  Person  $person  Whose.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Proof>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Proof::query()->where('person_id', $person->id)->orderByDesc('id');
        $found = $this->pager->page($query, $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return $found->withItems(array_values(array_filter($found->items, static fn (mixed $proof): bool => $proof instanceof Proof)));
    }

    /**
     * The proofs that hold today and run out on or before a day, the soonest first, as the notice before a
     * proof runs out reads them.
     *
     * @param  string  $today  Today, `Y-m-d`.
     * @param  string  $through  The last day, `Y-m-d`.
     * @return list<Proof>
     */
    public function runningOutBy(string $today, string $through): array
    {
        return array_values(self::holding(Proof::query(), $today)->where('runs_out_on', '<=', $through)->orderBy('runs_out_on')->orderBy('id')->get()->all());
    }

    /**
     * The people some proofs name as who recorded or ended them, in one read.
     *
     * @param  list<Proof>  $proofs  The proofs.
     * @return array<int, Person> Each person by their row key.
     */
    public function actorsOf(array $proofs): array
    {
        $keys = [];
        foreach ($proofs as $proof) {
            foreach ([$proof->recorded_by_person_id, $proof->ended_by_person_id] as $key) {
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
     * Move each proof that names the person a merge merges away, as who showed it, recorded it or ended it,
     * to the person kept, through the audit path (MEM-14).
     *
     * @param  PersonMerge  $merge  The merge.
     */
    public function moveReferences(PersonMerge $merge): void
    {
        foreach (Proof::personColumns() as $column) {
            foreach (Proof::query()->where($column, $merge->from->id)->orderBy('id')->get() as $proof) {
                $proof->setAttribute($column, $merge->to->id);
                $proof->save();
            }
        }
    }

    /**
     * A query held to the proofs that hold on a day: not ended, and running out on or after it.
     *
     * @param  Builder<Proof>  $query  The query.
     * @param  string  $day  The day, `Y-m-d`.
     * @return Builder<Proof>
     */
    private static function holding(Builder $query, string $day): Builder
    {
        return $query->whereNull('ended_at')->where('runs_out_on', '>=', $day);
    }
}
