<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\Access\AccessAgeLines;
use App\Models\Areas\Area;
use App\Models\Tools\Tool;
use App\Support\Access\AgeLineInForce;
use App\Support\Areas\AreaChain;

/**
 * Age lines for a unit test of the decider: every place has the lines the test said, none unless it says,
 * so that every band reads alone; each place asked about is counted.
 */
final class ScriptedAccessAgeLines implements AccessAgeLines
{
    /** @var list<AgeLineInForce> The lines of every place, youngest band first. */
    public array $lines = [];

    /** How many times a place was asked about. */
    public int $asked = 0;

    /**
     * The lines of a place: what the test said, wherever.
     *
     * @param  Tool|Area  $place  The place.
     * @param  ?AreaChain  $chain  The chain the asker read.
     * @return list<AgeLineInForce>
     */
    #[\Override]
    public function listLines(Tool|Area $place, ?AreaChain $chain = null): array
    {
        $this->asked++;

        return $this->lines;
    }
}
