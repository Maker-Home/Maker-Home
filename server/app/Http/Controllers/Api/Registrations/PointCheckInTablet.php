<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\Registrations\PointCheckInTabletRequest;
use App\Http\Resources\Hardware\CheckInTablet;
use App\Models\Sessions\Session;
use App\Services\Hardware\CheckInTabletResources;
use App\Services\Hardware\HardwarePointing;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\InputRecords;
use App\Support\Api\StandardRefusals;
use App\Support\Hardware\HardwareAtSession;
use App\Support\Refusal;

/**
 * Point a check-in tablet at a session (docs/design.md HW-11): from then until the session's window ends, the
 * tablet's key checks people in there, by a scan or a name typed, and makes a signature request at check-in,
 * and reaches nothing else. An instructor of the session points an idle tablet at it from the session's page or
 * the teacher card, and an admin who checks people in to every session at any session; an integration key given
 * the permission may as well, and is recorded as who pointed it. A tablet pointed here already is answered
 * as it stands, and nothing is written. The tablet is named in the body and asked as a record of the path is:
 * one the caller may not reach is refused exactly as an id of none is refused them (SEC-10).
 */
final readonly class PointCheckInTablet
{
    /**
     * @param  HardwarePointing  $pointing  Points it.
     * @param  CheckInTabletResources  $resources  The tablet's answer.
     * @param  ActedByCaller  $actors  Who points it: the caller's person, or an integration key.
     */
    public function __construct(
        private HardwarePointing $pointing,
        private CheckInTabletResources $resources,
        private ActedByCaller $actors,
    ) {}

    /**
     * Point it.
     *
     * @param  PointCheckInTabletRequest  $request  The tablet.
     * @param  Session  $sessionId  The class the path names.
     * @return CheckInTablet|Refusal A refusal: `noCredential` for a caller who is neither a person signed in nor a key on record;
     *                               `permissionMissing` for a tablet the caller may not reach, and
     *                               for an id of none to a caller who may not reach every piece; `notFound`
     *                               for an id of none to one who may, and for a tablet retired by now; `sessionCanceled`;
     *                               `sessionEnded` once the class's window has closed; `takenByAnother` for a
     *                               tablet that reaches another class now.
     */
    public function __invoke(PointCheckInTabletRequest $request, Session $sessionId): CheckInTablet|Refusal
    {
        $tablet = InputRecords::of($request)->one('hardwareId', HardwareAtSession::class);
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        if (! $tablet instanceof HardwareAtSession) {
            return StandardRefusals::notFound();
        }
        $pointed = $this->pointing->point($tablet->hardware, $sessionId, $by);

        return $pointed instanceof Refusal ? $pointed : $this->resources->one($pointed, $sessionId);
    }
}
