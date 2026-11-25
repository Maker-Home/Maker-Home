<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\Registrations\PointCheckInTabletRequest;
use App\Http\Resources\Hardware\CheckInTablet;
use App\Models\Events\Event;
use App\Services\Hardware\CheckInTabletAnswers;
use App\Services\Hardware\HardwarePointing;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Hardware\HardwareAtEvent;
use App\Support\Refusal;

/**
 * Point a check-in tablet at a class (docs/design.md HW-11): from then until the class's window ends, the
 * tablet's key checks people in there, by a scan or a name typed, and makes a signature request at check-in,
 * and reaches nothing else. An instructor of the class points an idle tablet at it from the class's page or
 * the teacher card, and an admin who checks people in to every class at any class; an integration key given
 * the permission may as well, and is recorded as who pointed it. A tablet pointed here already is answered
 * as it stands, and nothing is written. The tablet is named in the body and asked as a record of the path is:
 * one the caller may not reach is refused exactly as an id of none is refused them (SEC-10).
 */
final readonly class PointCheckInTablet
{
    /**
     * @param  HardwarePointing  $pointing  Points it.
     * @param  CheckInTabletAnswers  $answers  The tablet's answer.
     * @param  ActedByCaller  $actors  Who points it: the caller's person, or an integration key.
     * @param  RecordPermissions  $records  Asks of the tablet what a record of the path is asked.
     */
    public function __construct(
        private HardwarePointing $pointing,
        private CheckInTabletAnswers $answers,
        private ActedByCaller $actors,
        private RecordPermissions $records,
    ) {}

    /**
     * Point it.
     *
     * @param  PointCheckInTabletRequest  $request  The tablet.
     * @param  Event  $eventId  The class the path names.
     * @return CheckInTablet|Refusal A refusal: `noCredential` for a caller who is neither a person signed in nor a key on record;
     *                               `permissionMissing` for a tablet the caller may not reach, and
     *                               for an id of none to a caller who may not reach every piece; `notFound`
     *                               for an id of none to one who may, and for a tablet retired by now; `eventCanceled`;
     *                               `eventEnded` once the class's window has closed; `takenByAnother` for a
     *                               tablet that reaches another class now.
     */
    public function __invoke(PointCheckInTabletRequest $request, Event $eventId): CheckInTablet|Refusal
    {
        $tablet = $this->records->fromBody($request, 'hardwareId', $request->hardwareId());
        if ($tablet instanceof Refusal) {
            return $tablet;
        }
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        if (! $tablet instanceof HardwareAtEvent) {
            return StandardRefusals::notFound();
        }
        $pointed = $this->pointing->point($tablet->hardware, $eventId, $by);

        return $pointed instanceof Refusal ? $pointed : $this->answers->one($pointed, $eventId);
    }
}
