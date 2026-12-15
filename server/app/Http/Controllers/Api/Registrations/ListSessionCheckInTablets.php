<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Hardware\CheckInTabletList;
use App\Models\Sessions\Session;
use App\Services\Hardware\CheckInTabletResources;
use App\Services\Hardware\HardwarePointing;
use App\Support\Api\Caller;
use App\Support\Hardware\SessionHardware;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * List the check-in tablets for a session's page, to point one at the session (docs/design.md HW-11): every one
 * that is not retired, by name, each with whether it reaches this session now and whether it is idle, and
 * where it is located and where it stands only to a caller who may see hardware. An instructor of the
 * session, and an admin who checks people in to every session, may; the list is asked of the session's hardware
 * ({@see SessionHardware}), so the key of a tablet pointed at the session is answered as for a session it does
 * not reach. Nothing is said of another session a tablet reaches.
 */
final readonly class ListSessionCheckInTablets
{
    /**
     * @param  HardwarePointing  $pointing  The tablets.
     * @param  CheckInTabletResources  $resources  Each tablet's answer.
     * @param  Authorizer  $permissions  Whether the caller reaches the session's hardware.
     */
    public function __construct(
        private HardwarePointing $pointing,
        private CheckInTabletResources $resources,
        private Authorizer $permissions,
    ) {}

    /**
     * The tablets.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Session  $sessionId  The class the path names.
     * @return CheckInTabletList|Refusal A refusal with code `permissionMissing` for a caller who does not reach the class's hardware.
     */
    public function __invoke(Request $request, Session $sessionId): CheckInTabletList|Refusal
    {
        $reached = $this->permissions->checkRecord(Caller::of($request), [Permission::EventsCheckInTabletView, Permission::EventsCheckInTabletMineView], new SessionHardware($sessionId));
        if ($reached instanceof Refusal) {
            return $reached;
        }
        $listed = $this->pointing->pieces();

        return new CheckInTabletList($this->resources->of($listed['pieces'], $listed['reached'], $sessionId));
    }
}
