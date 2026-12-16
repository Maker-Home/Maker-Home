<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\Services\Sessions\CheckInTabletsCard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE …/{sessionId}/check-in-tablets/{hardwareId}`, under the teaching card and under the admin's session
 * page: Release, on the card "Check-in tablets", behind its "are you sure" (docs/design.md HW-11):
 * releases a tablet pointed at the class sooner than its window ends (`releaseCheckInTablet`), and goes
 * back to the page it was pressed on, which redraws the card in place ({@see CheckInTabletsCard::release()}).
 */
final readonly class ReleaseCheckInTablet
{
    /**
     * @param  CheckInTabletsCard  $card  The card's presses.
     */
    public function __construct(private CheckInTabletsCard $card) {}

    /**
     * The press.
     *
     * @param  Request  $request  The form, and the route's page to go back to.
     * @param  string  $sessionId  The class, from the path.
     * @param  string  $hardwareId  The tablet, from the path.
     */
    public function __invoke(Request $request, string $sessionId, string $hardwareId): RedirectResponse
    {
        return $this->card->release($request, $sessionId, $hardwareId);
    }
}
