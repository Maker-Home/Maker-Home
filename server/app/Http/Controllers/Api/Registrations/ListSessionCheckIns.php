<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\Registrations\ListSessionCheckInsRequest;
use App\Http\Resources\Registrations\CheckInList;
use App\Models\Sessions\Session;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\RegistrationResources;
use App\Services\Registrations\RosterAuthorization;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List a session's check-ins, newest first (docs/design.md EVT-9, POR-12), for the teacher card and the
 * roster's page, each with who, how many guests they bring, when
 * they arrived and were checked in, what they have left to sign and whether they came late or left early. A caller who
 * reads the roster as an instructor of the session is given every person by name and nothing more of them;
 * anyone else who reads the roster is given every person too, as a reference ({@see RosterAuthorization::shown()}).
 */
final readonly class ListSessionCheckIns
{
    /**
     * @param  CheckIns  $checkIns  The check-ins.
     * @param  RegistrationResources  $resources  The answer for each.
     * @param  RosterAuthorization  $authorization  Whose check-ins the caller is given.
     */
    public function __construct(
        private CheckIns $checkIns,
        private RegistrationResources $resources,
        private RosterAuthorization $authorization,
    ) {}

    /**
     * One page of the check-ins.
     *
     * @param  ListSessionCheckInsRequest  $request  The page.
     * @param  Session  $sessionId  The class the path names.
     * @return CheckInList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListSessionCheckInsRequest $request, Session $sessionId): CheckInList|Refusal
    {
        $caller = Caller::of($request);
        $page = $this->checkIns->page($sessionId, $request->page(), fn (array $registrations): array => $this->authorization->shown($caller, $sessionId, $registrations));
        if ($page instanceof Refusal) {
            return $page;
        }

        return new CheckInList($this->resources->checkIns($sessionId, $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
