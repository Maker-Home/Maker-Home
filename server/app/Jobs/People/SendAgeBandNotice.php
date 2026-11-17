<?php

declare(strict_types=1);

namespace App\Jobs\People;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\People\AgeBandNotices;

/**
 * Sends the notice ahead of a birthday that moves a person into another age band to the person and each
 * of their guardians (docs/design.md AGE-7, MSG-2), once the transaction that claimed it has committed,
 * since the notifier refuses inside one. Its reason is checked as it is sent; the notifier sends nothing
 * twice for one cause.
 */
final class SendAgeBandNotice extends QueuedJob
{
    /**
     * @param  string  $personId  The public id of the person whose birthday it is.
     * @param  int  $turns  The age they turn, the first of the band.
     */
    public function __construct(
        public readonly string $personId,
        public readonly int $turns,
    ) {}

    /**
     * Send it.
     *
     * @param  AgeBandNotices  $notices  Sends it.
     */
    public function handle(AgeBandNotices $notices): void
    {
        $notices->send($this->personId, $this->turns);
    }
}
