<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\Services\Sessions\CheckInTabletsCard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT …/{sessionId}/check-in-tablets/{hardwareId}`: Point here on the card Check-in tablets of the teaching
 * card and of the admin's session page, which points an available tablet at the session and redraws the card
 * in place (HW-11).
 */
final readonly class PointCheckInTablet
{
    /**
     * @param  CheckInTabletsCard  $card  The card's presses.
     */
    public function __construct(private CheckInTabletsCard $card) {}

    /**
     * The press.
     *
     * @param  Request  $request  The form, and the route's page to go back to.
     */
    public function __invoke(Request $request, string $sessionId, string $hardwareId): RedirectResponse
    {
        return $this->card->point($request, $sessionId, $hardwareId);
    }
}
