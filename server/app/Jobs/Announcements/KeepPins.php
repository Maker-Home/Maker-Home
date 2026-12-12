<?php

declare(strict_types=1);

namespace App\Jobs\Announcements;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Announcements\PinSync;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Keeps each current announcement in the pinned destinations it ticked (docs/design.md MSG-12), and gives
 * each destination back what it held before at the end, unless someone changed it ({@see PinSync}).
 * Safe to run twice: a run started while another is at work finds its lock and does nothing, and a destination is
 * written only when what it should hold changes. The announcements part's service provider schedules it each
 * minute; it takes no parameters, so a person may also schedule it, or run it by hand.
 */
final readonly class KeepPins implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'announcements.keepPins';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Keeps each current announcement in the pinned destinations it ticked, and gives each destination back what it held before at the end, unless someone changed it.';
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
     * Keep the destinations.
     *
     * @param  PinSync  $keeping  Keeps them.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(PinSync $keeping, LoggerInterface $log, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static function () use ($keeping, $log): bool {
                self::keep($keeping, $log);

                return true;
            });

            return;
        }
        self::keep($keeping, $log);
    }

    /**
     * Keep them, as whoever is acting.
     *
     * @param  PinSync  $keeping  Keeps them.
     * @param  LoggerInterface  $log  The log.
     */
    private static function keep(PinSync $keeping, LoggerInterface $log): void
    {
        $run = $keeping->run();
        if ($run !== null && $run->didAnything()) {
            $log->info('Pinned destinations kept', ['opened' => $run->opened, 'written' => $run->written, 'leftChanged' => $run->leftChanged, 'failed' => $run->failed, 'closed' => $run->closed]);
        }
    }
}
