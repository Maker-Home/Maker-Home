<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Hardware\CheckInTabletList;
use App\Models\Events\Event;
use App\Services\Hardware\CheckInTabletAnswers;
use App\Services\Hardware\HardwarePointing;
use App\Support\Api\Caller;
use App\Support\Hardware\EventHardware;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * List the check-in tablets for a class's page, to point one at the class (docs/design.md HW-11): every one
 * that is not retired, by name, each with whether it reaches this class now and whether it is idle, and
 * where it is located and where it stands only to a caller who may see hardware. An instructor of the
 * class, and an admin who checks people in to every class, may; the list is asked of the class's hardware
 * ({@see EventHardware}), so the key of a tablet pointed at the class is answered as for a class it does
 * not reach. Nothing is said of another class a tablet reaches.
 */
final readonly class ListEventCheckInTablets
{
    /**
     * @param  HardwarePointing  $pointing  The tablets.
     * @param  CheckInTabletAnswers  $answers  Each tablet's answer.
     * @param  PermissionAnswer  $permissions  Whether the caller reaches the class's hardware.
     */
    public function __construct(
        private HardwarePointing $pointing,
        private CheckInTabletAnswers $answers,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * The tablets.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Event  $eventId  The class the path names.
     * @return CheckInTabletList|Refusal A refusal with code `permissionMissing` for a caller who does not reach the class's hardware.
     */
    public function __invoke(Request $request, Event $eventId): CheckInTabletList|Refusal
    {
        $reached = $this->permissions->forRecord(Caller::of($request), [Permission::EventsCheckInTabletView, Permission::EventsCheckInTabletMineView], new EventHardware($eventId));
        if ($reached instanceof Refusal) {
            return $reached;
        }
        $listed = $this->pointing->pieces();

        return new CheckInTabletList($this->answers->of($listed['pieces'], $listed['reached'], $eventId));
    }
}
