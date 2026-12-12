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
 * Return a tool to service (docs/design.md ACC-12, R598, SEC-59): its mark is lifted, and the access check from
 * hardware located at it decides as before. An admin presses Return to service on the Tools page or the
 * tool's page. It asks a recent reauthentication. A tool in service is answered as it is.
 */
final readonly class ReturnToolToService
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
     * Lift the mark.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  ToolRecord  $toolId  The tool the path named.
     * @return Tool|Refusal A refusal with code `notFound` for a tool that is retired.
     */
    public function __invoke(Request $request, ToolRecord $toolId): Tool|Refusal
    {
        $tool = $this->tools->returnToService($toolId);

        return $tool instanceof Refusal ? $tool : $this->resources->tool($tool, Caller::of($request));
    }
}
