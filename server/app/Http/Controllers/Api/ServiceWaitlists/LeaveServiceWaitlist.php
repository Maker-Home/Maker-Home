<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ServiceWaitlists;

use App\Contracts\People\PersonRecords;
use App\Http\Resources\ServiceWaitlists\ServiceWaitlistEntry;
use App\Models\Services\ServiceWaitlistEntry as ServiceWaitlistEntryRecord;
use App\Services\Services\ServiceWaitlistAnswers;
use App\Services\Services\ServiceWaitlists;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Leave the waitlist of an extra service (docs/design.md SVC-10): the portal's Leave the waitlist and No
 * thanks, and the admin's Delete on a service's waitlist, call it. The entry ends as left. With a unit
 * offered this declines it, and the unit is offered on at once. One ended is answered as it stands.
 */
final readonly class LeaveServiceWaitlist
{
    /**
     * @param  ServiceWaitlists  $waitlists  Leaves it.
     * @param  ServiceWaitlistAnswers  $answers  The answer.
     * @param  PersonRecords  $people  Who leaves it.
     */
    public function __construct(
        private ServiceWaitlists $waitlists,
        private ServiceWaitlistAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Leave it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  ServiceWaitlistEntryRecord  $serviceWaitlistEntryId  The entry the path names.
     */
    public function __invoke(Request $request, ServiceWaitlistEntryRecord $serviceWaitlistEntryId): ServiceWaitlistEntry
    {
        $caller = Caller::of($request);
        $by = $caller->personId === null ? null : $this->people->find($caller->personId->value);

        return $this->answers->one($this->waitlists->leave($serviceWaitlistEntryId, $by), $caller);
    }
}
