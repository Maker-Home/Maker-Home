<?php

declare(strict_types=1);

namespace App\Jobs\Registrations;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Registrations\PrerequisiteCancels;

/**
 * Cancels, right after a session's attendance is submitted, each later registration that rested on it and has
 * no window to register for another class (docs/design.md CERT-5): pushed in the transaction that submitted
 * it, so a later session that starts within the window, or one with no class open to take first, is canceled
 * at once rather than at the next hourly run. It runs what that run runs ({@see PrerequisiteCancels}), and
 * while a run holds the claim it is put back to try again a minute later, since that run may have read its
 * registrations before the submission was committed.
 */
final class CancelPrerequisitesNotPassedNow extends QueuedJob
{
    /** How long it waits to try again while a run holds the claim. */
    private const int AGAIN_AFTER_SECONDS = 60;

    /**
     * Cancel what is due.
     *
     * @param  PrerequisiteCancels  $cancels  Cancels them.
     */
    public function handle(PrerequisiteCancels $cancels): void
    {
        if ($cancels->cancelDue() === null) {
            // A run holds the claim, and may have read its registrations before the submission was committed.
            $this->release(self::AGAIN_AFTER_SECONDS);
        }
    }
}
