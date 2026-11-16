<?php

declare(strict_types=1);

namespace App\Jobs\Billing;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Billing\EndedTermVoids;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Every hour, voids what is left of each term that has ended unpaid (docs/design.md PAY-29, D269), each by
 * a void of its own ({@see EndedTermVoids}). It decides nothing derived: whether a term has ended is asked
 * as it runs, and a line voided owes nothing, so a second run voids nothing twice. The billing part
 * schedules it, from its service provider; it takes no parameters, so a person may also schedule it, or
 * run it by hand.
 */
final readonly class VoidEndedTerms implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'billing.voidEndedTerms';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Drops what is left of each bill for a membership or a service that ended before it was paid.';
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
     * Void what is left of each ended term.
     *
     * @param  EndedTermVoids  $voids  Voids them.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(EndedTermVoids $voids, LoggerInterface $log, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static function () use ($voids, $log): bool {
                self::voidAll($voids, $log);

                return true;
            });

            return;
        }
        self::voidAll($voids, $log);
    }

    /**
     * Void them, as whoever is acting.
     *
     * @param  EndedTermVoids  $voids  Voids them.
     * @param  LoggerInterface  $log  The log.
     */
    private static function voidAll(EndedTermVoids $voids, LoggerInterface $log): void
    {
        $voided = $voids->voidDue();
        if ($voided > 0) {
            $log->info('Ended terms voided', ['lines' => $voided]);
        }
    }
}
