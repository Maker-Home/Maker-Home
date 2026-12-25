<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Hardware\CheckInTabletList;
use App\Models\Sessions\Session;
use App\Services\Registrations\SessionCheckInTabletsInclude;
use App\Support\Api\Caller;
use App\Support\Hardware\SessionHardware;
use App\Support\Refusal;

/**
 * List the check-in tablets that can be pointed at a session (HW-11): every one that is not retired, by
 * name, each with whether it reaches this session now and whether it is idle, and where it is located and
 * where it stands only to a caller who may see hardware. An instructor of the session, and an admin who
 * checks people in to every session, may; the list is asked of the session's hardware
 * ({@see SessionHardware}), so the key of a tablet pointed at the session is answered as for a session it
 * does not reach. Nothing is said of another session a tablet reaches. The read of the session gives the
 * first page as its include `checkInTablets`.
 */
final readonly class ListSessionCheckInTablets
{
    /**
     * @param  SessionCheckInTabletsInclude  $tablets  The page, as the read of the session's include builds it.
     * @param  Authorizer  $permissions  Whether the caller reaches the session's hardware.
     */
    public function __construct(
        private SessionCheckInTabletsInclude $tablets,
        private Authorizer $permissions,
    ) {}

    /**
     * One page of the tablets.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Session  $sessionId  The class the path names.
     * @return CheckInTabletList|Refusal A refusal with code `permissionMissing` for a caller who does not reach the class's hardware, and `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Session $sessionId): CheckInTabletList|Refusal
    {
        $reached = $this->permissions->checkRecord(Caller::of($request), [Permission::EventsCheckInTabletView, Permission::EventsCheckInTabletMineView], new SessionHardware($sessionId));
        if ($reached instanceof Refusal) {
            return $reached;
        }

        return $this->tablets->page($sessionId, $request->page());
    }
}
