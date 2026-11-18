<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Portal\TeachingWalkIns;
use Illuminate\Http\RedirectResponse;

/**
 * `DELETE /portal/teaching/{eventId}/meetings/{meetingId}/walkInCode`: Close on a class's card
 * (docs/design.md EVT-40, POR-12): forgets the event walk-in code kept for the card's panel, and goes
 * back to the card at the meeting ({@see TeachingWalkIns::close()}). It calls nothing: the code runs out
 * by itself.
 */
final readonly class CloseWalkInCode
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
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting the card shows.
     */
    public function __invoke(string $eventId, string $meetingId): RedirectResponse
    {
        return $this->walkIns->close($eventId, $meetingId);
    }
}
