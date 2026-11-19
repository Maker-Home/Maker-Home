<?php

declare(strict_types=1);

namespace App\Jobs\NoShows;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\NoShows\RegistrationBlockEndAnnouncements;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Every day, tells of each approved block from registering that ran out, once: the person is told they can
 * register again and the hook `registrationBlock.ended` is announced (docs/design.md EVT-21). It decides
 * nothing derived: whether a block holds is worked out whenever it is asked, and a block stops holding at
 * its end whether or not this has run. Safe to run twice, and a run after a gap tells of every block that
 * ran out meanwhile. The no-shows part's service provider schedules it daily; it takes no parameters, so a
 * person may also schedule it.
 */
final readonly class AnnounceRegistrationBlocksEnded implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'noShows.announceRegistrationBlocksEnded';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Tells each person whose block from registering ran out that they can register again, once for each block.';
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
     * @param  RegistrationBlockEndAnnouncements  $announcements  Finds and marks what ran out.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(RegistrationBlockEndAnnouncements $announcements, LoggerInterface $log, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static function () use ($announcements, $log): bool {
                self::announceAll($announcements, $log);

                return true;
            });

            return;
        }
        self::announceAll($announcements, $log);
    }

    /**
     * Announce them, as whoever is acting.
     *
     * @param  RegistrationBlockEndAnnouncements  $announcements  Finds and marks what ran out.
     * @param  LoggerInterface  $log  The log.
     */
    private static function announceAll(RegistrationBlockEndAnnouncements $announcements, LoggerInterface $log): void
    {
        $announced = $announcements->announce();
        if ($announced > 0) {
            $log->info('Ended blocks from registering announced', ['announced' => $announced]);
        }
    }
}
