<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Registrations\RegistrantList;
use App\Models\Sessions\Session;
use App\Services\Registrations\RegistrationsInclude;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List who is registered for a session, the roster (docs/design.md ADM-1, EVT-9, EVT-10, EVT-12): each
 * person's name, where their registration stands and what they have left to sign of what the session
 * asks, whether they attended, their no-show marks and their mark of completion, the first registered
 * first, canceled ones included. An instructor of the session is given every person, and only what taking
 * attendance needs; anyone else who reads the roster is given every person too. Its pages are read as the
 * session's include of them reads its first ({@see RegistrationsInclude::page()}).
 */
final readonly class ListSessionRegistrations
{
    /**
     * @param  RegistrationsInclude  $registrations  The pages of the roster, as the session's include reads its first.
     */
    public function __construct(private RegistrationsInclude $registrations) {}

    /**
     * One page of who is registered.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Session  $sessionId  The session the path named.
     * @return RegistrantList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Session $sessionId): RegistrantList|Refusal
    {
        return $this->registrations->page($sessionId, $request->page(), Caller::of($request));
    }
}
