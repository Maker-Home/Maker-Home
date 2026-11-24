<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Resources\Hardware\CheckInTablet;
use App\Models\Events\Event;
use App\Services\Hardware\CheckInTabletAnswers;
use App\Services\Hardware\HardwarePointing;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Hardware\HardwareAtEvent;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Point a check-in tablet at a class (docs/design.md HW-11): from then until the class's window ends, the
 * tablet's key checks people in there, by a scan or a name typed, and makes a signature request at check-in,
 * and reaches nothing else. An instructor of the class points an idle tablet at it from the class's page or
 * the teacher card, and an admin who checks people in to every class at any class; an integration key given
 * the permission may as well, and is recorded as who pointed it. A tablet pointed here already is answered
 * as it stands, and nothing is written.
 */
final readonly class PointCheckInTablet
{
    /**
     * @param  HardwarePointing  $pointing  Points it.
     * @param  CheckInTabletAnswers  $answers  The tablet's answer.
     * @param  ActedByCaller  $actors  Who points it: the caller's person, or an integration key.
     */
    public function __construct(
        private HardwarePointing $pointing,
        private CheckInTabletAnswers $answers,
        private ActedByCaller $actors,
    ) {}

    /**
     * Point it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Event  $eventId  The class the path names.
     * @param  HardwareAtEvent  $hardwareId  The tablet the path names, under the class.
     * @return CheckInTablet|Refusal A refusal: `notFound` for a tablet retired by now; `eventCanceled`;
     *                               `eventEnded` once the class's window has closed; `takenByAnother` for a
     *                               tablet that reaches another class now.
     */
    public function __invoke(Request $request, Event $eventId, HardwareAtEvent $hardwareId): CheckInTablet|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::notFound();
        }
        $pointed = $this->pointing->point($hardwareId->hardware, $eventId, $by);

        return $pointed instanceof Refusal ? $pointed : $this->answers->one($pointed, $eventId);
    }
}
