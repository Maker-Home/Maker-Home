<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tools;

use App\Http\Resources\Tools\Tool;
use App\Models\Tools\Tool as ToolRecord;
use App\Services\Places\PlaceResources;
use App\Services\Tools\Tools;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Retire a tool (docs/design.md ACC-29): it is kept, since the access record names it, and read and
 * listed, and takes no change. An admin presses Retire on the Tools page. It is refused while hardware
 * that is not retired is located at it. A tool retired already is answered as it is.
 */
final readonly class RetireTool
{
    /**
     * @param  Tools  $tools  The tools.
     * @param  PlaceResources  $resources  The tool's answer.
     */
    public function __construct(
        private Tools $tools,
        private PlaceResources $resources,
    ) {}

    /**
     * Retire it.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  ToolRecord  $toolId  The tool the path named.
     * @return Tool|Refusal A refusal with code `stillInUse` while hardware is located at it.
     */
    public function __invoke(Request $request, ToolRecord $toolId): Tool|Refusal
    {
        $tool = $this->tools->retire($toolId);

        return $tool instanceof Refusal ? $tool : $this->resources->tool($tool, Caller::of($request));
    }
}
