<?php

declare(strict_types=1);

namespace App\Services\EventChangeRequests;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Support\Api\Caller;

/**
 * Which requests to move or cancel a class a caller is given (docs/design.md EVT-11): every one to a caller
 * who reads every request, and to anyone else, an instructor of the class among them, only those they asked.
 * The list of a class's requests, one request's read and a request's place in its list all ask it here, so
 * none of them can show a caller a request another would not.
 */
final readonly class EventChangeRequestSight
{
    /**
     * @param  PermissionAnswer  $permissions  Whether the caller reads every request.
     * @param  PersonRecords  $people  The person signed in.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private PersonRecords $people,
    ) {}

    /**
     * Whose requests the caller is given, by the row key of the person who asked them: null for anyone's,
     * where the caller reads every request; the caller's own person's otherwise, and 0, which names nobody,
     * for a caller with no person.
     *
     * @param  Caller  $caller  Who reads.
     */
    public function askedBy(Caller $caller): ?int
    {
        if ($this->permissions->holdsForEveryRecord($caller, Permission::EventsEventChangeRequestView) === true) {
            return null;
        }
        $signedIn = $caller->signedInPersonId();

        return ($signedIn === null ? null : $this->people->find($signedIn->value))->id ?? 0;
    }

    /**
     * Whether the caller is given one request.
     *
     * @param  Caller  $caller  Who reads.
     * @param  EventChangeRequest  $request  The request.
     */
    public function sees(Caller $caller, EventChangeRequest $request): bool
    {
        $askedBy = $this->askedBy($caller);

        return $askedBy === null || $askedBy === $request->requested_by_person_id;
    }
}
