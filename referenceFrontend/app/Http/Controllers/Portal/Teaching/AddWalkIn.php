<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Portal\TeachingWalkIns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/teaching/{eventId}/meetings/{meetingId}/walkInCodes`: Add a walk-in, New code and Add
 * another walk-in on a class's card (docs/design.md EVT-40, POR-12): makes an event walk-in code, keeps
 * its secret for the card's panel, and goes back to the card at the meeting ({@see TeachingWalkIns::make()}).
 */
final readonly class AddWalkIn
{
    /**
     * @param  TeachingWalkIns  $walkIns  The card's event walk-in.
     */
    public function __construct(
        private TeachingWalkIns $walkIns,
    ) {}

    /**
     * The press.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting the card shows.
     */
    public function __invoke(Request $request, string $eventId, string $meetingId): RedirectResponse
    {
        return $this->walkIns->make($request, $eventId, $meetingId);
    }
}
