<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\Access\AccessHours;
use App\Models\Areas\Area;
use App\Models\Tools\Tool;
use App\Support\Access\AreaHoursInForce;
use App\Support\Areas\AreaChain;
use App\Support\Hours\WeeklyHours;

/**
 * Areas' hours for a unit test of the decider: each area of the chain the asker read has the hours the test
 * gave it by its row key, none unless it says, so that every area is open at every hour; each place asked
 * about is kept.
 */
final class ScriptedAccessHours implements AccessHours
{
    /** @var array<int, WeeklyHours> The hours of each area, by its row key. */
    public array $hours = [];

    /** @var list<Tool|Area> Each place asked about, in order. */
    public array $asked = [];

    /**
     * The hours of each area of the chain the asker read that the test gave hours, nearest first; none where
     * it read none.
     *
     * @param  Tool|Area  $place  The place, kept.
     * @param  ?AreaChain  $chain  The chain the asker read.
     * @return list<AreaHoursInForce>
     */
    #[\Override]
    public function listHours(Tool|Area $place, ?AreaChain $chain = null): array
    {
        $this->asked[] = $place;
        $inForce = [];
        foreach ($chain->areas ?? [] as $area) {
            if (isset($this->hours[$area->id]) && ! $this->hours[$area->id]->isEmpty()) {
                $inForce[] = new AreaHoursInForce($area, $this->hours[$area->id]);
            }
        }

        return $inForce;
    }

    /**
     * Give an area hours.
     *
     * @param  Area  $area  The area, with its row key.
     * @param  WeeklyHours  $hours  Its hours.
     */
    public function give(Area $area, WeeklyHours $hours): void
    {
        $this->hours[$area->id] = $hours;
    }
}
