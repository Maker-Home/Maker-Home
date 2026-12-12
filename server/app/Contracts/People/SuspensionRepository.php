<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Support\ActedBy;
use App\Support\Audit\RecordGone;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Suspending a person and lifting it (docs/design.md MEM-10). It takes effect at once, stops access
 * everywhere, is separate from payment, and is derived at every moment from the rows: lifting it
 * restores whatever standing the facts give. A suspension announces `membership.suspended` and a
 * lifting `membership.reinstated`, each naming the person.
 */
interface SuspensionRepository
{
    /**
     * Suspend a person from now. A person already suspended is not suspended again, whatever the new
     * reason or end: the suspension that holds stays as it is and nothing is written or announced (R77).
     *
     * @param  Person  $person  The person.
     * @param  string  $reason  Why, as the admin wrote it.
     * @param  ActedBy  $by  Who suspends them: a person, or an integration key.
     * @param  ?\DateTimeImmutable  $until  When it ends by itself, after now; null to hold until lifted.
     * @return Suspension|Refusal The suspension made, or a refusal: `alreadySuspended` when one holds
     *                            now, or `invalidArgument` naming `until` when it is not after now.
     *
     * @throws RecordGone When the person, or the person who suspends them, was merged into another.
     */
    public function suspend(Person $person, string $reason, ActedBy $by, ?\DateTimeImmutable $until = null): Suspension|Refusal;

    /**
     * Lift every suspension of the person that holds now.
     *
     * @param  Person  $person  The person.
     * @param  ActedBy  $by  Who lifts it: a person, or an integration key.
     * @return bool Whether one held.
     *
     * @throws RecordGone When the person, or the person who lifts it, was merged into another.
     */
    public function reinstate(Person $person, ActedBy $by): bool;

    /**
     * The suspension of the person that holds now, the latest made if several do; null when none does.
     *
     * @param  Person  $person  The person.
     */
    public function findCurrent(Person $person): ?Suspension;

    /**
     * The suspension that holds now of each of some people, as {@see findCurrent()} answers for one, in one read.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, Suspension> By the people's row keys; a person no suspension holds for is not there.
     */
    public function getCurrentByPerson(array $people): array;

    /**
     * Whether the person is suspended now.
     *
     * @param  Person  $person  The person.
     */
    public function isSuspended(Person $person): bool;

    /**
     * When the latest suspension of the person that has begun began, whether it holds now or was lifted
     * or ended since; null when none has begun. A sign-in session made before it never comes back, so it
     * is what judging a session live reads (SEC-21), whether or not the listener that ends the sessions
     * has run.
     *
     * @param  Person  $person  The person.
     */
    public function getLastBeganAt(Person $person): ?CarbonImmutable;

    /**
     * Every suspension of one person, whether it holds now, was lifted or ended, as a query a list
     * bounds and orders itself, such as the person's activity (ADM-2).
     *
     * @param  Person  $person  The person.
     * @return Builder<Suspension>
     */
    public function queryForPerson(Person $person): Builder;

    /**
     * Which of some people were suspended at a moment, past, present or to come, by the one rule that
     * says whether a suspension holds: from its start until its end or its lifting.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int> The row keys of those suspended then.
     */
    public function listSuspendedAt(array $personKeys, \DateTimeImmutable $at): array;

    /**
     * Which of some people were suspended at each of some moments, as {@see listSuspendedAt()} answers for
     * one moment, in one read for every moment asked.
     *
     * @param  list<array{personKeys: list<int>, at: \DateTimeImmutable}>  $asked  The people asked of at each moment.
     * @return list<list<int>> In the order asked: the row keys of those suspended then.
     */
    public function listSuspendedAtMoments(array $asked): array;

    /**
     * The people suspended at a moment, by the same rule, as a query that selects their row keys, for a
     * list to keep or leave out (`whereIn('id', ...)`).
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @return Builder<Suspension>
     */
    public function querySuspendedPeopleAt(\DateTimeImmutable $at): Builder;
}
