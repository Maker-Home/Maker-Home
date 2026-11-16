<?php

declare(strict_types=1);

namespace App\Jobs\Recovery;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Recovery\MethodSavedNotices;

/**
 * Send a request to save a payment method again, once, with a new link (docs/design.md PAY-49): pushed when
 * an admin sends it again, and sent under the reminder's own origin, so it goes once. A request that no
 * longer asks sends nothing. It carries the request's id and the reminder's, and no link: the link is made
 * as it is sent.
 */
final class SendMethodRequestReminder extends QueuedJob
{
    /**
     * @param  string  $requestId  The request's public id.
     * @param  string  $reminderId  The reminder's own id.
     */
    public function __construct(public readonly string $requestId, public readonly string $reminderId) {}

    /**
     * Send it.
     *
     * @param  MethodSavedNotices  $notices  Sends it.
     */
    public function handle(MethodSavedNotices $notices): void
    {
        $notices->sendReminder($this->requestId, $this->reminderId);
    }
}
