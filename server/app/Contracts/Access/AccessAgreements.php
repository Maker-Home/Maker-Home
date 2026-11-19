<?php

declare(strict_types=1);

namespace App\Contracts\Access;

use App\Enums\Access\WaiverStatus;
use App\Models\People\Person;
use App\Services\Access\AccessDecision;

/**
 * What the access decision reads of agreements (docs/design.md AGR-4, AGR-8, ACC-2 step 5, P5): whether a
 * person is current in the liability waiver at a moment. The waiver is the agreement registration for an
 * event reads as the waiver, so a door, a tool and a class ask one agreement. The registrations part
 * implements it. It answers facts as they stand and decides nothing: whether they let anyone in is
 * {@see AccessDecision}'s alone. It writes nothing.
 */
interface AccessAgreements
{
    /**
     * Where a person stands in the waiver at a moment. A person under 18 is current only with the
     * signatures the waiver asks of them and of a parent or guardian (AGR-8).
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public function waiverOf(Person $person, \DateTimeImmutable $at): WaiverStatus;
}
