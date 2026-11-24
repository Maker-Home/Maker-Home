<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Models\Events\Event;
use App\Services\Hardware\HardwarePointing;
use App\Support\Hardware\HardwareAtEvent;
use App\Support\Refusal;

/**
 * Release a check-in tablet from a class sooner than the class's window ends (docs/design.md HW-11): it is
 * idle at once, and its key reaches nothing. Whoever may point a tablet at the class may release it. A
 * tablet that does not reach this class is answered the same, and nothing is written.
 */
final readonly class ReleaseCheckInTablet
{
    /**
     * @param  HardwarePointing  $pointing  Releases it.
     */
    public function __construct(private HardwarePointing $pointing) {}

    /**
     * Release it.
     *
     * @param  Event  $eventId  The class the path names.
     * @param  HardwareAtEvent  $hardwareId  The tablet the path names, under the class.
     * @return ?Refusal A refusal with code `notFound` for a tablet retired by now; nothing otherwise.
     */
    public function __invoke(Event $eventId, HardwareAtEvent $hardwareId): ?Refusal
    {
        return $this->pointing->release($hardwareId->hardware, $eventId);
    }
}
