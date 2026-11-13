<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Support\Audit\RecordGone;
use App\Support\Refusal;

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
}
