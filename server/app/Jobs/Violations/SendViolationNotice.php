<?php

declare(strict_types=1);

namespace App\Jobs\Violations;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Violations\ViolationNotices;

/**
 * Tell a person, and a guardian while they are under 18, that a violation was recorded on them or withdrawn
 * (docs/design.md VIO-6), pushed in the transaction that recorded or withdrew it.
 */
final class SendViolationNotice extends QueuedJob
{
    /** The notice of a violation recorded. */
    public const string RECORDED = 'recorded';

    /** The notice of a violation withdrawn. */
    public const string WITHDRAWN = 'withdrawn';

    /**
     * @param  string  $violationId  The violation's public id.
     * @param  string  $what  {@see RECORDED} or {@see WITHDRAWN}.
     */
    public function __construct(public readonly string $violationId, public readonly string $what) {}

    /**
     * Send it.
     *
     * @param  ViolationNotices  $notices  Sends it.
     */
    public function handle(ViolationNotices $notices): void
    {
        $this->what === self::WITHDRAWN ? $notices->sendWithdrawn($this->violationId) : $notices->sendRecorded($this->violationId);
    }
}
