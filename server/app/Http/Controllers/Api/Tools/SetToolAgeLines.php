<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tools;

use App\Http\Requests\Places\SetAgeLinesRequest;
use App\Http\Resources\Tools\Tool;
use App\Models\Tools\Tool as ToolRecord;
use App\Services\Access\PlaceAgeLines;
use App\Services\Places\PlaceResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Set a tool's age lines (docs/design.md AGE-4, PRM-13): for each age band, whether a person of it may use
 * the tool by themselves, only while their guardian is present, or not at all, sent whole. A band with no
 * line reads alone. A line on an area holds for everything inside it, so the line in force at the tool is
 * the strictest of its own and of each area above it. A retired tool takes no lines.
 */
final readonly class SetToolAgeLines
{
    /**
     * @param  PlaceAgeLines  $ageLines  The age lines of tools and areas.
     * @param  PlaceResources  $resources  The tool's answer.
     */
    public function __construct(
        private PlaceAgeLines $ageLines,
        private PlaceResources $resources,
    ) {}

    /**
     * Set them.
     *
     * @param  SetAgeLinesRequest  $request  The lines.
     * @param  ToolRecord  $toolId  The tool the path named.
     * @return Tool|Refusal A refusal with code `ageBandUnknown` for a line whose age starts no band,
     *                      `invalidArgument` for a band given two lines, `notFound` for a tool that is retired, or `unavailable` before the update that adds age lines has run.
     */
    public function __invoke(SetAgeLinesRequest $request, ToolRecord $toolId): Tool|Refusal
    {
        $tool = $this->ageLines->setForTool($toolId, $request->ageLines());

        return $tool instanceof Refusal ? $tool : $this->resources->tool($tool, Caller::of($request));
    }
}
