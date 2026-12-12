<?php

declare(strict_types=1);

namespace App\Contracts\Access;

use App\Models\People\Person;
use App\Services\Access\AccessDecision;
use App\Support\Access\AgreementNotCurrent;
use App\Support\Areas\AreaChain;

/**
 * What the access decision reads of agreements (docs/design.md ACC-30, ACC-2 step 5, AGR-4, AGR-8, P5): the
 * agreements a place requires that a person is not current in at a moment. A place requires what its area
 * and every area above it lists, and a place in no area what every area at the top lists. The agreements
 * part implements it. It answers facts as they stand and decides nothing: whether they let anyone in is
 * {@see AccessDecision}'s alone. It writes nothing.
 */
interface AccessAgreements
{
    /**
     * The agreements a place requires that a person is not current in at a moment, in the place's order: the
     * nearest area's first. A person under 18 is current only with the signatures an agreement asks of them
     * and of a parent or guardian (AGR-8).
     *
     * @param  Person  $person  The person.
     * @param  AreaChain  $chain  The place's chain, nearest first; empty for a place in no area.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<AgreementNotCurrent> Empty where they are current in all, or the place requires none.
     */
    public function listNotCurrent(Person $person, AreaChain $chain, \DateTimeImmutable $at): array;
}
