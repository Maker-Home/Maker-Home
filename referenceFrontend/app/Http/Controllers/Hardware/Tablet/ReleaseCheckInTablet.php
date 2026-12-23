<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\Services\Sessions\CheckInTabletsCard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE …/{sessionId}/check-in-tablets/{hardwareId}`: Release on the card Check-in tablets, behind its
 * confirm, which releases a tablet pointed at the session sooner than its window ends and redraws the card in
 * place (HW-11).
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
     */
    public function __invoke(Request $request, string $sessionId, string $hardwareId): RedirectResponse
    {
        return $this->card->release($request, $sessionId, $hardwareId);
    }
}
