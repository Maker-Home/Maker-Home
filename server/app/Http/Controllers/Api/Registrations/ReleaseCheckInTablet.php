<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Models\Sessions\Session;
use App\Services\Hardware\HardwarePointing;
use App\Support\Hardware\HardwareAtSession;
use App\Support\Refusal;

/**
 * Release a check-in tablet from a session sooner than the session's window ends (docs/design.md HW-11): it is
 * idle at once, and its key reaches nothing. Whoever may point a tablet at the session may release it. A
 * tablet that does not reach this session is answered the same, and nothing is written.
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
     * @param  Session  $sessionId  The class the path names.
     * @param  HardwareAtSession  $hardwareId  The tablet the path names, under the class.
     * @return ?Refusal A refusal with code `notFound` for a tablet retired by now; nothing otherwise.
     */
    public function __invoke(Session $sessionId, HardwareAtSession $hardwareId): ?Refusal
    {
        return $this->pointing->release($hardwareId->hardware, $sessionId);
    }
}
