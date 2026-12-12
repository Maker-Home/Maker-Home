<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tools;

use App\Http\Requests\Places\OutOfServiceMarkRequest;
use App\Http\Resources\Tools\Tool;
use App\Models\Tools\Tool as ToolRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Places\PlaceResources;
use App\Services\Tools\Tools;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Take a tool out of service with a reason (docs/design.md ACC-12, R598): from now on every access check
 * from hardware located at it is refused with `outOfService`, and that hardware reads the reason in its
 * own state. Sent again, it replaces the reason and keeps when the mark was made. An admin presses Take
 * out of service on the Tools page or the tool's page. A retired tool takes no mark.
 *
 * An integration key given the permission marks it too, and the mark records the key as who made it
 * (API-22). Until the migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class TakeToolOutOfService
{
    /**
     * @param  Tools  $tools  The tools.
     * @param  ActedByCaller  $actors  Who marks it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the record keeps the key yet.
     * @param  PlaceResources  $resources  The tool's answer.
     */
    public function __construct(
        private Tools $tools,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private PlaceResources $resources,
    ) {}

    /**
     * Mark it.
     *
     * @param  OutOfServiceMarkRequest  $request  The reason.
     * @param  ToolRecord  $toolId  The tool the path named.
     * @return Tool|Refusal A refusal: `unavailable` for a key while the update that keeps it has not run; `notFound` for a tool that is retired.
     */
    public function __invoke(OutOfServiceMarkRequest $request, ToolRecord $toolId): Tool|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'take tools out of service', ['tools.out_of_service_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $tool = $this->tools->takeOutOfService($toolId, $request->reason(), $by);

        return $tool instanceof Refusal ? $tool : $this->resources->tool($tool, $caller);
    }
}
