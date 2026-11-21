<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\Access\AccessPlans;
use App\Enums\Memberships\Standing;
use App\Models\Memberships\Plan;
use App\Support\Access\PlanGrant;
use App\Support\Hours\WeeklyHours;
use App\Support\Memberships\PersonStanding;

/**
 * Plans for a unit test of the decider: the grants the test said, or, until it says, one grant of every
 * area at every hour in the standing the decider was given ({@see ScriptedStandings}) and hands on, so that
 * a test of the other steps finds step 4 as the standing alone made it. Nothing is kept between questions
 * but each moment asked about.
 */
final class ScriptedAccessPlans implements AccessPlans
{
    /** @var ?list<PlanGrant> The grants of every person; null for one of every area at every hour. */
    public ?array $grants = null;

    /** @var list<\DateTimeImmutable> Each moment asked about, in order. */
    public array $askedAt = [];

    /**
     * The grants: what the test said.
     *
     * @param  PersonStanding  $standing  Where the person stands, as the decider was answered.
     * @param  \DateTimeImmutable  $at  The moment, kept.
     * @return list<PlanGrant>
     */
    #[\Override]
    public function grantsAt(PersonStanding $standing, \DateTimeImmutable $at): array
    {
        $this->askedAt[] = $at;
        if ($this->grants !== null) {
            return $this->grants;
        }
        $own = $standing->standing;

        return $own === Standing::Good || $own === Standing::Grace ? [self::grant($own)] : [];
    }

    /**
     * A grant of a plan.
     *
     * @param  Standing  $standing  Its membership's standing: good or grace.
     * @param  list<int>  $areaKeys  The areas it grants; none for every area.
     * @param  list<int>  $aboveKeys  The areas above them.
     * @param  ?WeeklyHours  $hours  Its hours; null for every hour.
     */
    public static function grant(Standing $standing = Standing::Good, array $areaKeys = [], array $aboveKeys = [], ?WeeklyHours $hours = null): PlanGrant
    {
        return new PlanGrant($standing, new Plan, $areaKeys, $aboveKeys, $hours ?? WeeklyHours::none());
    }
}
