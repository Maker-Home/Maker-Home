<?php

declare(strict_types=1);

namespace App\Jobs\System;

use App\Support\System\AlertHandler;

/**
 * Says, at the alert place, how many errors were logged and not alerted, once posts go again
 * (docs/design.md LOG-5): an error left out by a pause or by the cap of a minute is otherwise said only
 * when the next error comes, and a fault that happens once may be the last. The system part's service
 * provider schedules it every minute; it carries no data. It is not a queued job: the scheduler runs it
 * in the tick, whose process carries the alert.
 */
final readonly class PostMissedAlerts
{
    /**
     * Post the count, if any errors were left out.
     *
     * @param  AlertHandler  $alerts  The alert's destination, which keeps the count.
     */
    public function handle(AlertHandler $alerts): void
    {
        $alerts->postMissed();
    }
}
