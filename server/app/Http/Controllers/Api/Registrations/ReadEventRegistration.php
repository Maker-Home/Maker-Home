<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\Registrations\ReadEventRegistrationRequest;
use App\Http\Resources\Registrations\Registration;
use App\Models\Registrations\Registration as RegistrationRecord;
use App\Services\Includes\IncludeReader;
use App\Services\Registrations\RegistrationResources;
use App\Support\Api\Caller;

/**
 * Read a registration for an event (docs/design.md EVT-3, POR-8): the event, the person, where it stands,
 * its price and its invoice. It is its person's record: one the caller may not reach is refused exactly
 * as an id that names nothing is refused them (SEC-10). The link that manages one registration, from its
 * confirmation, reads that one registration whole but for who registered it, and so does the link that
 * appeals its no-show, which reads no step of the ladder (SEC-32, EVT-22).
 *
 * A caller names in `include` what to give beside the registration (API-25, R577, R579): its messages (EVT-46),
 * the first page of their own list, which goes on from the page's `nextCursor`. The answer then carries
 * `included`, `includable` and `includeWaiting`. An include the caller may not be given is left out, and the
 * call is never refused for it. Without `include` the registration alone is answered.
 */
final readonly class ReadEventRegistration
{
    /**
     * @param  RegistrationResources  $resources  The answer.
     * @param  IncludeReader  $includes  Gives the includes named.
     */
    public function __construct(
        private RegistrationResources $resources,
        private IncludeReader $includes,
    ) {}

    /**
     * The registration.
     *
     * @param  ReadEventRegistrationRequest  $request  The includes named, and the caller.
     * @param  RegistrationRecord  $eventRegistrationId  The registration the path names.
     */
    public function __invoke(ReadEventRegistrationRequest $request, RegistrationRecord $eventRegistrationId): Registration
    {
        $caller = Caller::of($request);
        $answer = $this->resources->read($eventRegistrationId, $caller);

        return $request->sentInclude() ? $answer->withIncluded($this->includes->read($caller, $eventRegistrationId, $eventRegistrationId->publicId(), $request->includes())) : $answer;
    }
}
