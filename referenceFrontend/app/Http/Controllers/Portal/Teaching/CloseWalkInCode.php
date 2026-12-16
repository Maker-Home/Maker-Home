<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Portal\TeachingWalkIns;
use Illuminate\Http\RedirectResponse;

/**
 * `DELETE /portal/teaching/{sessionId}/walk-in-code`: Close on a class's card
 * (docs/design.md EVT-40, POR-12): forgets the session walk-in code kept for the card's panel, and goes
 * back to the card ({@see TeachingWalkIns::close()}). It calls nothing: the code runs out
 * by itself.
 */
final readonly class CloseWalkInCode
{
    /**
     * @param  TeachingWalkIns  $walkIns  The card's session walk-in.
     */
    public function __construct(
        private TeachingWalkIns $walkIns,
    ) {}

    /**
     * The press.
     *
     * @param  string  $sessionId  The class.
     */
    public function __invoke(string $sessionId): RedirectResponse
    {
        return $this->walkIns->close($sessionId);
    }
}
