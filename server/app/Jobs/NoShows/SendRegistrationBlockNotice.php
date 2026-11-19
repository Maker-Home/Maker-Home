<?php

declare(strict_types=1);

namespace App\Jobs\NoShows;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\NoShows\RegistrationBlockNotices;

/**
 * Sends a notice of a block from registering (docs/design.md EVT-21, MSG-2): pushed in the transaction that
 * approved or ended it, so a change rolled back leaves no job, and run in the worker, outside any
 * transaction, as the notifier needs. A notice whose transport cannot take it now throws, and the job is
 * tried again; the notifier sends nothing twice for one block.
 */
final class SendRegistrationBlockNotice extends QueuedJob
{
    /**
     * @param  string  $notice  Which notice: {@see RegistrationBlockNotices::BLOCKED} or {@see RegistrationBlockNotices::ENDED}.
     * @param  string  $blockId  The public id of the block.
     */
    public function __construct(
        public readonly string $notice,
        public readonly string $blockId,
    ) {}

    /**
     * Send it.
     *
     * @param  RegistrationBlockNotices  $notices  Sends it.
     */
    public function handle(RegistrationBlockNotices $notices): void
    {
        $notices->send($this->notice, $this->blockId);
    }
}
