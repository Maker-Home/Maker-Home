<?php

declare(strict_types=1);

namespace App\Jobs\Access;

use App\Contracts\Scheduling\SchedulableJob;
use App\Services\Access\ToolSessionAnnouncements;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Every minute, announces `toolSession.ended` for each tool session whose limit passed with no end heard, once
 * for each session, from a minute after its limit (ACC-9, docs/design.md section 6.3). It looks back one day
 * and no further: a session whose limit passed while the scheduler was stopped for longer than a day is
 * never announced by it, though its reader's late end still announces it. It ends nothing and writes nothing on a
 * session: a session not ended by its limit ended then, whether or not this has run (P6). It calls no
 * outside system and messages nobody; the hooks it announces go only to the server's own listeners and to
 * the webhook subscriptions an admin set up. Safe to run twice, and two runs at once announce each end
 * once. The access part's service provider schedules it; it takes no parameters, so a person may also
 * schedule it.
 */
final readonly class AnnounceEndedToolSessions implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'access.announceEndedToolSessions';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Announces the end of each tool session whose time ran out with no end heard, once each.';
    }

    /**
     * It takes none.
     *
     * @return list<JobParameter>
     */
    #[\Override]
    public static function parameters(): array
    {
        return [];
    }

    /**
     * The job.
     *
     * @param  JobArguments  $arguments  None.
     */
    #[\Override]
    public static function fromArguments(JobArguments $arguments): self
    {
        return new self;
    }

    /**
     * Announce.
     *
     * @param  ToolSessionAnnouncements  $announcements  Finds, claims and announces each end.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(ToolSessionAnnouncements $announcements, LoggerInterface $log): void
    {
        $announced = $announcements->announceUnended();
        if ($announced > 0) {
            $log->info('Tool session ends announced', ['announced' => $announced]);
        }
    }
}
