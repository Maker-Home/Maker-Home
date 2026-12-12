<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\People\PersonRepository;
use App\Http\Requests\Registrations\ReadEventWalkInCodeRequest;
use App\Http\Resources\Registrations\EventWalkInCode as EventWalkInCodeResource;
use App\Models\Registrations\EventWalkInCode;
use App\Services\Registrations\EventWalkInCodeResources;
use App\Services\Registrations\EventWalkInCodes;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Read an event walk-in code (docs/design.md EVT-40): the event it lets a person into, when it runs out and
 * where it stands. The page a person opens by scanning the code reads it first.
 *
 * Anyone may read it with the code's secret, in the query: its id alone is answered as a code that does not
 * exist, and a wrong secret is written as a refused credential against the caller's address, and its
 * refusal counted once, as a failure of the class by the rate limit step. It names
 * nobody. While the code is the caller's to use, `open`, or being paid for or used by their own purchase
 * or registration, it gives the event whole, an event for members included, as the code lets them in, and
 * what its seat costs them (`price`), so their page shows what they pay before they pay it. A caller who is
 * signed in is told what the code is to them (`yours`), worked out with what it lifts, so their page says
 * what is so before they press.
 */
final readonly class ReadEventWalkInCode
{
    /**
     * @param  EventWalkInCodes  $codes  The secret's check.
     * @param  EventWalkInCodeResources  $resources  The answer.
     * @param  PersonRepository  $people  The caller signed in.
     */
    public function __construct(
        private EventWalkInCodes $codes,
        private EventWalkInCodeResources $resources,
        private PersonRepository $people,
    ) {}

    /**
     * Read it.
     *
     * @param  ReadEventWalkInCodeRequest  $request  The secret.
     * @param  EventWalkInCode  $eventWalkInCodeId  The code the path names.
     * @return EventWalkInCodeResource|Refusal A refusal with code `notFound` for a wrong secret.
     */
    public function __invoke(ReadEventWalkInCodeRequest $request, EventWalkInCode $eventWalkInCodeId): EventWalkInCodeResource|Refusal
    {
        $proven = $this->codes->proven($eventWalkInCodeId, $request->secret(), AddressDetails::of($request)->callerAddress());

        if ($proven instanceof Refusal) {
            return $proven;
        }
        $caller = Caller::of($request);
        $signedIn = $caller->signedInPersonId();

        return $this->resources->read($eventWalkInCodeId, $caller, $signedIn === null ? null : $this->people->find($signedIn->value), $request->pricingLevelId());
    }
}
