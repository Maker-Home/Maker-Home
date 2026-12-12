<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tools;

use App\Http\Resources\Tools\Tool;
use App\Models\Tools\Tool as ToolRecord;
use App\Services\Places\PlaceResources;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read a tool (docs/design.md ACC-29, ACC-12): its facts, whether it is in service, and the hardware
 * located at it, each piece with its state, for a caller who may see hardware
 * there. A tool's page reads it when it opens.
 */
final readonly class ReadTool
{
    /**
     * @param  PlaceResources  $answers  The tool's answer.
     */
    public function __construct(private PlaceResources $answers) {}

    /**
     * The tool.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  ToolRecord  $toolId  The tool the path named.
     */
    public function __invoke(Request $request, ToolRecord $toolId): Tool
    {
        return $this->answers->tool($toolId, Caller::of($request));
    }
}
