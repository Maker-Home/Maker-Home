<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Support\Audit\RecordGone;
use App\Support\Refusal;
use Carbon\CarbonImmutable;

/**
 * Suspending a person and lifting it (docs/design.md MEM-10). It takes effect at once, stops access
 * everywhere, is separate from payment, and is derived at every moment from the rows: lifting it
 * restores whatever standing the facts give. A suspension announces `membership.suspended` and a
 * lifting `membership.reinstated`, each naming the person.
 */
interface Suspensions
{
    /**
     * Suspend a person from now. For a person already suspended a new suspension is made only when it
     * would hold longer than the one holding (no end where that one has one, or a later end), and is
     * announced; otherwise they are left as they are and the suspension holding is answered.
     *
     * @param  Person  $person  The person.
     * @param  string  $reason  Why, as the admin wrote it.
     * @param  Person  $by  Who suspends them.
     * @param  ?\DateTimeImmutable  $until  When it ends by itself, after now; null to hold until lifted.
     * @return Suspension|Refusal The suspension that holds, or a refusal with code `malformed` naming
     *                            `until` when it is not after now.
     *
     * @throws RecordGone When either person was merged into another.
     */
    public function suspend(Person $person, string $reason, Person $by, ?\DateTimeImmutable $until = null): Suspension|Refusal;

    /**
     * Lift every suspension of the person that holds now.
     *
     * @param  Person  $person  The person.
     * @param  Person  $by  Who lifts it.
     * @return bool Whether one held.
     *
     * @throws RecordGone When either person was merged into another.
     */
    public function reinstate(Person $person, Person $by): bool;

    /**
     * The suspension of the person that holds now, the latest made if several do; null when none does.
     *
     * @param  Person  $person  The person.
     */
    public function current(Person $person): ?Suspension;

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
    public function lastBegan(Person $person): ?CarbonImmutable;

    /**
     * Which of some people were suspended at a moment, past, present or to come, by the one rule that
     * says whether a suspension holds: from its start until its end or its lifting.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int> The row keys of those suspended then.
     */
    public function suspendedAt(array $personKeys, \DateTimeImmutable $at): array;
}
