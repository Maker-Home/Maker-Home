<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tools;

use App\Http\Resources\Tools\Tool;
use App\Models\Tools\Tool as ToolRecord;
use App\Services\Places\PlaceResources;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read a tool (ACC-29, ACC-12): its facts, whether it is in service, and the hardware located at it, each
 * piece with its state, for a caller who may see hardware there.
 */
final readonly class ReadTool
{
    /**
     * @param  PlaceResources  $resources  The tool's answer.
     */
    public function __construct(private PlaceResources $resources) {}

    /**
     * The tool.
     */
    public function __invoke(Request $request, ToolRecord $toolId): Tool
    {
        return $this->resources->tool($toolId, Caller::of($request));
    }
}
