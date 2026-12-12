<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\People\ReadPerson;
use App\Http\Resources\People\Person as PersonResource;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Audit\RecordGone;

/**
 * A person as their read gives them to the caller, built again under the locks every writer of the people part
 * takes ({@see UnmergedPeople}), for the check of a write's `If-Match` (docs/design.md API-26, MEM-14): what
 * {@see ReadPerson} answers without includes, and nothing to a caller the read's permission does not reach for
 * that person ({@see ReadPermission}), who so drew no version.
 *
 * The check is the first act of the write's transaction, so it takes the rows the writer takes, in the same
 * order: the person written about, and the caller's own person, whom a writer names as who acted (a
 * suspension, a reinstatement), each through {@see UnmergedPeople::hold()}, in row-key order. The writer's own
 * hold then asks for rows the transaction holds already, and no two writers wait on each other. A person
 * merged away is no record to answer, and is refused as the writer would refuse them.
 */
final readonly class PersonReadResource implements PathRecordResource
{
    /** The path parameter that names a person. */
    public const string PARAMETER = 'personId';

    /**
     * @param  PersonViews  $views  The read's view of the person.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares, for this person.
     * @param  UnmergedPeople  $standing  The people part's one lock of people's rows, in their key order.
     */
    public function __construct(
        private PersonViews $views,
        private ReadPermission $reads,
        private UnmergedPeople $standing,
    ) {}

    /**
     * Hold the person the path names and the caller's own person, and answer the first as their read would;
     * nothing where the read would refuse the caller.
     *
     * @param  ResolvedPath  $path  The path's records, the person among them.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws RecordGone When the person, or the caller's own person, was merged into another.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?PersonResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof Person || ! $this->readsFor($caller, $named)) {
            return null;
        }
        $this->standing->hold($named, ...self::othersHeld($named, $caller));

        return $this->getResource($named, $caller);
    }

    /**
     * Whether the person's read gives the caller this person.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The person.
     */
    public function readsFor(Caller $caller, Person $person): bool
    {
        return $this->reads->isGrantedFor($caller, ReadPerson::class, $person);
    }

    /**
     * The person as their read gives them to the caller, read again as stored; the caller holds the row's lock.
     *
     * @param  Person  $person  The person, whose row the transaction holds.
     * @param  Caller  $caller  Who is calling.
     */
    public function getResource(Person $person, Caller $caller): PersonResource
    {
        return PersonResource::of($this->views->of($person->fresh() ?? $person, $caller));
    }

    /**
     * The people the check holds beside the person written about: the caller's own person, where the caller
     * signs in as one and it is another person; none for an integration key alone.
     *
     * @param  Person  $subject  The person written about.
     * @param  Caller  $caller  Who is calling.
     * @return list<Person>
     */
    private static function othersHeld(Person $subject, Caller $caller): array
    {
        if ($caller->personId === null || $caller->personId->value === $subject->public_id) {
            return [];
        }
        $own = Person::query()->where('public_id', $caller->personId->value)->first();

        return $own === null ? [] : [$own];
    }
}
