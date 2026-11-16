<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tools;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\Places\OutOfServiceMarkRequest;
use App\Http\Resources\Tools\Tool;
use App\Models\Tools\Tool as ToolRecord;
use App\Services\Places\PlaceAnswers;
use App\Services\Tools\Tools;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Take a tool out of service with a reason (docs/design.md ACC-12, R598): from now on every access check
 * from hardware located at it is refused with `outOfService`, and that hardware reads the reason in its
 * own state. Sent again, it replaces the reason and keeps when the mark was made. An admin presses Take
 * out of service on the Tools page or the tool's page. A retired tool takes no mark.
 */
final readonly class TakeToolOutOfService
{
    /**
     * @param  Tools  $tools  The tools.
     * @param  PersonRecords  $people  The person who marks it.
     * @param  PlaceAnswers  $answers  The tool's answer.
     */
    public function __construct(
        private Tools $tools,
        private PersonRecords $people,
        private PlaceAnswers $answers,
    ) {}

    /**
     * Mark it.
     *
     * @param  OutOfServiceMarkRequest  $request  The reason.
     * @param  ToolRecord  $toolId  The tool the path named.
     * @return Tool|Refusal A refusal with code `notFound` for a tool that is retired.
     */
    public function __invoke(OutOfServiceMarkRequest $request, ToolRecord $toolId): Tool|Refusal
    {
        $caller = Caller::of($request);
        $by = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        $tool = $this->tools->takeOutOfService($toolId, $request->reason(), $by);

        return $tool instanceof Refusal ? $tool : $this->answers->tool($tool, $caller);
    }
}
