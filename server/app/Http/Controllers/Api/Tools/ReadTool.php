<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tools;

use App\Http\Requests\Tools\ReadToolRequest;
use App\Http\Resources\Tools\Tool;
use App\Models\Tools\Tool as ToolRecord;
use App\Services\Includes\IncludeReader;
use App\Services\Places\PlaceResources;
use App\Support\Api\Caller;

/**
 * Read a tool (ACC-29, ACC-12): its facts, whether it is in service, and the hardware located at it, each
 * piece with its state, for a caller who may see hardware there.
 *
 * A caller names in `include` what to give beside it (API-25): what it requires, the agreements and the ID check
 * from the areas it is in, the first page of listToolRequirements. The answer then carries `included`,
 * `includable` and `includeWaiting`; without `include` the tool alone is answered.
 */
final readonly class ReadTool
{
    /**
     * @param  PlaceResources  $resources  The tool's answer.
     * @param  IncludeReader  $includes  Gives the includes named.
     */
    public function __construct(
        private PlaceResources $resources,
        private IncludeReader $includes,
    ) {}

    /**
     * The tool.
     *
     * @param  ReadToolRequest  $request  The includes named, and the caller.
     * @param  ToolRecord  $toolId  The tool the path named.
     */
    public function __invoke(ReadToolRequest $request, ToolRecord $toolId): Tool
    {
        $caller = Caller::of($request);
        $answer = $this->resources->tool($toolId, $caller);

        return $request->sentInclude() ? $answer->withIncluded($this->includes->read($caller, $toolId, $toolId->publicId(), $request->includes())) : $answer;
    }
}
