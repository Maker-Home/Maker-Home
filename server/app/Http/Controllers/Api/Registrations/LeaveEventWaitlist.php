<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Registrations\WaitlistEntry;
use App\Models\Registrations\EventWaitlistEntry;
use App\Services\Registrations\WaitlistAnswers;
use App\Services\Registrations\Waitlists;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Leave an event's waitlist (docs/design.md EVT-31): the place ends as left. With a seat offered this says
 * no to it, and the seat passes on at once. An admin of events removes a place this way. One ended is
 * answered as it stands.
 */
final readonly class LeaveEventWaitlist
{
    /**
     * @param  Waitlists  $waitlists  Leaves it.
     * @param  WaitlistAnswers  $answers  The answer.
     * @param  PersonRecords  $people  Who leaves it.
     * @param  PermissionAnswer  $permissions  Whether the caller lists who is registered.
     */
    public function __construct(
        private Waitlists $waitlists,
        private WaitlistAnswers $answers,
        private PersonRecords $people,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Leave it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  EventWaitlistEntry  $eventWaitlistEntryId  The place the path names.
     */
    public function __invoke(Request $request, EventWaitlistEntry $eventWaitlistEntryId): WaitlistEntry
    {
        $caller = Caller::of($request);
        $by = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        $left = $this->waitlists->leave($eventWaitlistEntryId, $by);

        return $this->answers->of([$left], true, $this->permissions->holdsForEveryRecord($caller, Permission::EventsRegistrationViewAll) === true)[0];
    }
}
