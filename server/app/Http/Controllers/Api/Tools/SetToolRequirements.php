<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tools;

use App\Http\Requests\Tools\SetToolRequirementsRequest;
use App\Http\Resources\Tools\Tool;
use App\Models\Tools\Tool as ToolRecord;
use App\Services\Access\PlaceRequirements;
use App\Services\Places\PlaceResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Set what a tool requires (docs/design.md CERT-2, ACC-2): the certifications a person must hold to use
 * it, sent whole. From the next check on, a person who does not hold each of them, current or due for
 * renewal, is refused there. An admin presses Add or Remove in a tool's Requires card. A retired tool
 * takes no list.
 */
final readonly class SetToolRequirements
{
    /**
     * @param  PlaceRequirements  $requirements  What tools and areas require.
     * @param  PlaceResources  $resources  The tool's answer.
     */
    public function __construct(
        private PlaceRequirements $requirements,
        private PlaceResources $resources,
    ) {}

    /**
     * Set it.
     *
     * @param  SetToolRequirementsRequest  $request  The certifications.
     * @param  ToolRecord  $toolId  The tool the path named.
     * @return Tool|Refusal A refusal with code `unknownReference` for a certification not found or
     *                      deleted, or `notFound` for a tool that is retired.
     */
    public function __invoke(SetToolRequirementsRequest $request, ToolRecord $toolId): Tool|Refusal
    {
        $tool = $this->requirements->setForTool($toolId, $request->certificationIds());

        return $tool instanceof Refusal ? $tool : $this->resources->tool($tool, Caller::of($request));
    }
}
