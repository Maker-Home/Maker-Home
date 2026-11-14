<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\CheckoutGuard;

use App\Services\CheckoutGuard\CheckoutPauses;

/**
 * Resume public checkout, in one step (docs/design.md SEC-12, SEC-29, W-69): the pause that holds ends
 * now, whether an admin or the guard made it. Declines counted before the resume no longer count toward
 * a new pause; while they still reach the first number in the window, every checkout asks a challenge.
 * With no pause holding nothing changes. Who resumed is recorded in the audit trail.
 */
final readonly class ResumePublicCheckout
{
    /**
     * @param  CheckoutPauses  $pauses  The pauses.
     */
    public function __construct(private CheckoutPauses $pauses) {}

    /**
     * Resume it.
     */
    public function __invoke(): null
    {
        $this->pauses->resume();

        return null;
    }
}
