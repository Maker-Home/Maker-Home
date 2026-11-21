<?php

declare(strict_types=1);

namespace App\Contracts\Access;

use App\Models\Areas\Area;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Support\Access\AreaHoursInForce;
use App\Support\Areas\AreaChain;

/**
 * What the access decision reads of areas' hours (docs/design.md ACC-16, ACC-2 step 4, P5, P6): the hours
 * of each area of a place's chain that has hours, as they are set now. An area's hours hold for everything
 * inside it, so those in force at a place are those of its own area and of every area above it. It answers
 * in one statement however deep the chain where the chain is given, one more where it reads the chain, and
 * none for a tool in no area, and decides nothing: what the hours mean at a moment is
 * {@see AccessDecision}'s alone. It writes nothing. The areas part implements it.
 */
interface AccessHours
{
    /**
     * The hours of each area of a place's chain that has hours.
     *
     * @param  Tool|Area  $place  The tool or the area, saved.
     * @param  ?AreaChain  $chain  The chain already read where the caller has it: the tool's area and every area above it, empty for a tool in no area, or the area and every area above it. Null reads it.
     * @return list<AreaHoursInForce> Nearest first; empty where no area of the chain has hours.
     */
    public function inForceAt(Tool|Area $place, ?AreaChain $chain = null): array;
}
