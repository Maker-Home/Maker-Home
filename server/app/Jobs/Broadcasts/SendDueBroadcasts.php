<?php

declare(strict_types=1);

namespace App\Jobs\Broadcasts;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Broadcasts\BroadcastSending;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Paces the sends of broadcasts (docs/design.md MSG-4): starts each send that is due, reaches the next of each
 * send's recipients and finishes each send that is done ({@see BroadcastSending}). It decides nothing about who
 * a send goes to beyond what that service works out. Safe to run twice: a run started while another is at
 * work finds its lock and does nothing, and a recipient is reached once. The broadcasts part's service provider
 * schedules it each minute; it takes no parameters, so a person may also schedule it, or run it by hand.
 */
final readonly class SendDueBroadcasts implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'broadcasts.sendDue';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Starts each broadcast whose send is due, sends the next of each send\'s recipients at the pace the transports allow, and finishes each send that is done.';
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
     * Run the sends.
     *
     * @param  BroadcastSending  $sending  Paces them.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(BroadcastSending $sending, LoggerInterface $log, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static function () use ($sending, $log): bool {
                self::send($sending, $log);

                return true;
            });

            return;
        }
        self::send($sending, $log);
    }

    /**
     * Run them, as whoever is acting.
     *
     * @param  BroadcastSending  $sending  Paces them.
     * @param  LoggerInterface  $log  The log.
     */
    private static function send(BroadcastSending $sending, LoggerInterface $log): void
    {
        $run = $sending->run();
        if ($run !== null && ($run->started + $run->reached + $run->finished) > 0) {
            $log->info('Sends of broadcasts run', ['started' => $run->started, 'reached' => $run->reached, 'finished' => $run->finished]);
        }
    }
}
