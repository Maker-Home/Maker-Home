<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\NoShows;

use App\Http\Resources\Registrations\Registration;
use App\Models\Registrations\Registration as RegistrationRecord;
use App\Services\NoShows\NoShowExcuses;
use App\Services\Registrations\RegistrationResources;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Clear a no-show's excuse (docs/design.md EVT-21), so it counts again on its person's ladder: where it
 * then calls for a block, one waits again. One with no excuse is left as it is. The answer is the
 * registration, as its read gives it.
 */
final readonly class ClearNoShowExcuse
{
    /**
     * @param  NoShowExcuses  $excuses  Clears it.
     * @param  RegistrationResources  $resources  The answer.
     */
    public function __construct(
        private NoShowExcuses $excuses,
        private RegistrationResources $resources,
    ) {}

    /**
     * Clear it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  RegistrationRecord  $eventRegistrationId  The registration the path names.
     */
    public function __invoke(Request $request, RegistrationRecord $eventRegistrationId): Registration
    {
        return $this->resources->read($this->excuses->clear($eventRegistrationId), Caller::of($request));
    }
}
