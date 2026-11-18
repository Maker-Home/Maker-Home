<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Models\Registrations\EventCheckIn;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\RosterReach;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Remove a check-in, which a second tap on a name does (docs/design.md EVT-9): the person is no longer
 * checked in at that meeting. Once attendance is submitted only an admin who manages events removes one.
 */
final readonly class RemoveEventCheckIn
{
    /**
     * @param  CheckIns  $checkIns  Removes it.
     * @param  RosterReach  $reach  Whether the caller manages events.
     */
    public function __construct(
        private CheckIns $checkIns,
        private RosterReach $reach,
    ) {}

    /**
     * Remove it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  EventCheckIn  $eventCheckInId  The check-in the path names.
     * @return Refusal|null Nothing, or a refusal: `attendanceSubmitted`.
     */
    public function __invoke(Request $request, EventCheckIn $eventCheckInId): ?Refusal
    {
        $event = $this->checkIns->eventOf($eventCheckInId);
        $removed = $this->checkIns->remove($eventCheckInId, $this->reach->manages(Caller::of($request), $event));

        return $removed instanceof Refusal ? $removed : null;
    }
}
