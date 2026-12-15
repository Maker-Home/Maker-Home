<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Portal\TeachingWalkIns;
use Illuminate\Http\RedirectResponse;

/**
 * `DELETE /portal/teaching/{eventId}/walkInCode`: Close on a class's card
 * (docs/design.md EVT-40, POR-12): forgets the event walk-in code kept for the card's panel, and goes
 * back to the card ({@see TeachingWalkIns::close()}). It calls nothing: the code runs out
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
     */
    public function __invoke(string $eventId): RedirectResponse
    {
        return $this->walkIns->close($eventId);
    }
}
