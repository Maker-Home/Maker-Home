<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\People\PersonRepository;
use App\Http\Resources\Registrations\Registration;
use App\Models\Registrations\Registration as RegistrationRecord;
use App\Services\NoShows\NoShowAcknowledgments;
use App\Services\Registrations\RegistrationResources;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Acknowledge the warning for a missed class (docs/design.md EVT-21): the person whose registration it is,
 * or their guardian, says they have seen it. Only a no-show that counts at the first step of the ladder is
 * acknowledged; a repeat changes nothing. It holds nothing back. A registration the caller may not reach
 * is refused exactly as an id that names nothing is refused them (SEC-10). The answer is the registration.
 */
final readonly class AcknowledgeNoShow
{
    /**
     * @param  NoShowAcknowledgments  $acknowledgments  Writes it.
     * @param  RegistrationResources  $resources  The answer.
     * @param  PersonRepository  $people  The caller.
     */
    public function __construct(
        private NoShowAcknowledgments $acknowledgments,
        private RegistrationResources $resources,
        private PersonRepository $people,
    ) {}

    /**
     * Acknowledge it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  RegistrationRecord  $eventRegistrationId  The registration the path names.
     * @return Registration|Refusal A refusal with code `notANoShow` where the registration is not a no-show
     *                              that counts at the first step.
     */
    public function __invoke(Request $request, RegistrationRecord $eventRegistrationId): Registration|Refusal
    {
        $caller = Caller::of($request);
        $by = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $acknowledged = $this->acknowledgments->acknowledge($eventRegistrationId, $by);

        return $acknowledged instanceof Refusal ? $acknowledged : $this->resources->read($acknowledged, $caller);
    }
}
