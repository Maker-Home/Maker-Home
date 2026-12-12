<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Resources\Registrations\EventWalkInCode;
use App\Models\Events\Event;
use App\Services\Permissions\RecordPermissions;
use App\Services\Registrations\EventWalkInCodeResources;
use App\Services\Registrations\EventWalkInCodes;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Add a walk-in: make an event walk-in code for an event one teaches (docs/design.md EVT-40), good for one
 * registration until it runs out, a person and the people they register with them, which a person at
 * the door scans to register and pay on their own phone. The
 * answer carries the code's secret, this once. A new press ends the caller's earlier code for the event
 * that nobody used.
 */
final readonly class CreateEventWalkInCode
{
    /**
     * @param  EventWalkInCodes  $codes  Makes the code.
     * @param  EventWalkInCodeResources  $resources  The answer.
     * @param  PersonRepository  $people  Who presses.
     */
    public function __construct(
        private EventWalkInCodes $codes,
        private EventWalkInCodeResources $resources,
        private PersonRepository $people,
    ) {}

    /**
     * Make it.
     *
     * @param  Request  $request  The call, which carries nothing.
     * @param  Event  $eventId  The event the path names.
     * @return EventWalkInCode|Refusal A refusal: `noCredential` for a caller who is neither a person signed in nor a key on record;
     *                                 `permissionMissing` for a person taken off the event
     *                                 meanwhile; `eventCanceled`; `registrationNotHere` for an event that
     *                                 is private or not registered for here; `attendanceSubmitted`.
     */
    public function __invoke(Request $request, Event $eventId): EventWalkInCode|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $made = $this->codes->make($eventId, $by);
        if ($made instanceof Refusal && $made->code === RefusalCode::PermissionMissing && $made->permission === Permission::EventsEventWalkInCodeMineCreate) {
            // A person taken off the event since the permission step: refused at the records, and counted as that step counts it.
            return RecordPermissions::notPermitted($request, Permission::EventsEventWalkInCodeMineCreate);
        }

        return $made instanceof Refusal ? $made : $this->resources->one($made->code, $made->secret);
    }
}
