<?php

declare(strict_types=1);

namespace App\Jobs\NoShows;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\NoShows\NoShowSettling;

/**
 * Settles the ladder of the people a session's no-shows changed for (docs/design.md EVT-21): pushed in the
 * transaction that submitted the session's attendance, for each of its no-shows, or that changed a check-in
 * of one registration after it, for that registration ({@see NoShowSettling}). It does nothing while the
 * migration of the no-shows' records is pending.
 */
final class SettleNoShows extends QueuedJob
{
    /**
     * @param  string  $sessionId  The public id of the class.
     * @param  ?string  $registrationId  The public id of the one registration whose check-in changed; null for each no-show of the class.
     */
    public function __construct(
        public readonly string $sessionId,
        public readonly ?string $registrationId = null,
    ) {}

    /**
     * Settle each person, announcing each no-show that counts.
     *
     * @param  NoShowSettling  $settling  Settles them.
     */
    public function handle(NoShowSettling $settling): void
    {
        $settling->settle($this->sessionId, $this->registrationId);
    }
}
