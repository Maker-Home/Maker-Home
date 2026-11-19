<?php

declare(strict_types=1);

namespace App\Jobs\NoShows;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\NoShows\NoShowAppealNotices;

/**
 * Sends a notice of an appeal of a no-show (docs/design.md EVT-22, MSG-2): pushed in the transaction that
 * granted or declined it, so a change rolled back leaves no job, and run in the worker, outside any
 * transaction, as the notifier needs. A notice whose transport cannot take it now throws, and the job is
 * tried again; the notifier sends nothing twice for one appeal.
 */
final class SendNoShowAppealNotice extends QueuedJob
{
    /**
     * @param  string  $notice  Which notice: {@see NoShowAppealNotices::GRANTED} or {@see NoShowAppealNotices::DECLINED}.
     * @param  string  $appealId  The public id of the appeal.
     */
    public function __construct(
        public readonly string $notice,
        public readonly string $appealId,
    ) {}

    /**
     * Send it.
     *
     * @param  NoShowAppealNotices  $notices  Sends it.
     */
    public function handle(NoShowAppealNotices $notices): void
    {
        $notices->send($this->notice, $this->appealId);
    }
}
