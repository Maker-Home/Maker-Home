<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventChangeRequests;

use App\Contracts\People\PersonRecords;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Services\EventChangeRequests\EventChangeRequests;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Withdraw a request to move or cancel a class (docs/design.md EVT-11): the instructor who asked takes it
 * back while it waits, and it leaves the events role's queue. A request another instructor of the class
 * asked is answered as one that is not there.
 */
final readonly class WithdrawEventChangeRequest
{
    /**
     * @param  EventChangeRequests  $requests  Withdraws it.
     * @param  PersonRecords  $people  Who withdraws it.
     */
    public function __construct(
        private EventChangeRequests $requests,
        private PersonRecords $people,
    ) {}

    /**
     * Withdraw it.
     *
     * @param  Request  $request  The call, which carries nothing.
     * @param  EventChangeRequest  $eventChangeRequestId  The request the path names.
     * @return ?Refusal Nothing once withdrawn; a refusal with code `changeRequestDecided` for one no longer waiting.
     */
    public function __invoke(Request $request, EventChangeRequest $eventChangeRequestId): ?Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        if ($by === null) {
            return StandardRefusals::notFound();
        }
        $withdrawn = $this->requests->withdraw($eventChangeRequestId, $by);

        return $withdrawn instanceof Refusal ? $withdrawn : null;
    }
}
