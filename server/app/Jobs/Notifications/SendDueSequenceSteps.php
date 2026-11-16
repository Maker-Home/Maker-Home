<?php

declare(strict_types=1);

namespace App\Jobs\Notifications;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Notifications\Sequences;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Sends each step of a sequence that is due, where its reason still holds (docs/design.md NTF-4, PAY-23,
 * decision 31): a bounded number of steps each run, with what one run does not reach left to the next
 * ({@see Sequences}). It decides nothing derived: whether a step's reason holds is asked of the part the
 * step belongs to as it sends. Safe to run twice: a step is claimed before it is sent, and the notifier
 * sends nothing twice for one step. The notifications part's service provider schedules it every ten
 * minutes; it takes no parameters, so a person may also schedule it, or run it by hand. It runs in the
 * tick, and a run started while another is at work finds its lock and sends nothing.
 */
final readonly class SendDueSequenceSteps implements SchedulableJob
{
    /** The most steps one run sends or stops. */
    public const int MOST_PER_RUN = 500;

    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'notifications.sendDueSequenceSteps';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Sends each step of a sequence of notifications that is due, where its reason still holds, and stops a sequence whose reason is gone.';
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
     * Send the steps that are due.
     *
     * @param  Sequences  $sequences  Sends them.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(Sequences $sequences, LoggerInterface $log, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static function () use ($sequences, $log): bool {
                self::send($sequences, $log);

                return true;
            });

            return;
        }
        self::send($sequences, $log);
    }

    /**
     * Send, as whoever is acting.
     *
     * @param  Sequences  $sequences  Sends them.
     * @param  LoggerInterface  $log  The log.
     */
    private static function send(Sequences $sequences, LoggerInterface $log): void
    {
        $done = $sequences->sendDue(self::MOST_PER_RUN);
        if ($done !== null && $done > 0) {
            $log->info('Steps of sequences sent or stopped', ['steps' => $done]);
        }
    }
}
