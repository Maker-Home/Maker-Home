<?php

declare(strict_types=1);

namespace App\Contracts\Access;

use App\Models\Areas\Area;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Support\Access\AgeLineInForce;
use App\Support\Areas\AreaChain;

/**
 * What the access decision reads of age lines (docs/design.md AGE-4, PRM-13, P5, P6): the line in force at
 * a tool or an area for every band as the bands are set now, each with the area it comes from. A line on an
 * area holds for everything inside it, as a mark does, so the line in force is the strictest of the place's
 * own and of each area above it. It answers in a fixed number of statements however deep the areas go, and
 * decides nothing: whether it lets anyone in is {@see AccessDecision}'s alone. It writes nothing. A tool's or
 * an area's read is drawn from it too, so the screen and the decision read one thing.
 */
interface AccessAgeLines
{
    /**
     * The line in force for every band at a place, youngest first.
     *
     * @param  Tool|Area  $place  The tool or the area, saved.
     * @param  ?AreaChain  $chain  The chain already read where the caller has it: the tool's area and every area above it, empty for a tool in no area, or the area and every area above it. Null reads it.
     * @return list<AgeLineInForce>
     */
    public function inForceAt(Tool|Area $place, ?AreaChain $chain = null): array;
}
