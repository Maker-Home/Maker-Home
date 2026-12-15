<?php

declare(strict_types=1);

namespace App\Services\SessionChangeRequests;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Models\SessionChangeRequests\SessionChangeRequest;
use App\Support\Api\Caller;

/**
 * Which requests to move or cancel a class a caller is given (docs/design.md EVT-11): every one to a caller
 * who reads every request, and to anyone else, an instructor of the class among them, only those they asked.
 * The list of a class's requests, one request's read and a request's place in its list all ask it here, so
 * none of them can show a caller a request another would not.
 */
final readonly class SessionChangeRequestVisibility
{
    /**
     * @param  Authorizer  $permissions  Whether the caller reads every request.
     * @param  PersonRepository  $people  The person signed in.
     */
    public function __construct(
        private Authorizer $permissions,
        private PersonRepository $people,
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
        if ($this->permissions->checkAllRecords($caller, Permission::EventsSessionChangeRequestView) === true) {
            return null;
        }
        $signedIn = $caller->signedInPersonId();

        return ($signedIn === null ? null : $this->people->find($signedIn->value))->id ?? 0;
    }

    /**
     * Whether the caller is given one request.
     *
     * @param  Caller  $caller  Who reads.
     * @param  SessionChangeRequest  $request  The request.
     */
    public function sees(Caller $caller, SessionChangeRequest $request): bool
    {
        $askedBy = $this->askedBy($caller);

        return $askedBy === null || $askedBy === $request->requested_by_person_id;
    }
}
