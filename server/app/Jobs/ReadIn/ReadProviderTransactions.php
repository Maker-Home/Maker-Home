<?php

declare(strict_types=1);

namespace App\Jobs\ReadIn;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\ReadIn\ProviderTransactionReading;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Reads the charges and refunds, one by one, of the payment plugins that report them (docs/design.md
 * PAY-14, SEC-45): each written once, from each plugin's mark up to now, at most half a year of a plugin a
 * run ({@see ProviderTransactionReading}). It decides nothing derived, and writes nothing to the ledger.
 * Safe to run twice: a transaction read again is the one already written. A plugin's refusal, fault or
 * slow answer stops the reading of that plugin alone, and leaves its mark for the next run. The read-in
 * part's service provider schedules it daily; it takes no parameters, so a person may also schedule it, or
 * run it by hand. It is not a queued job: the scheduler runs it in the tick, and a run started while
 * another is at work finds the first's lock and reads nothing.
 */
final readonly class ReadProviderTransactions implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'readIn.readProviderTransactions';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Reads the charges and refunds, one by one, of each payment company that lists them.';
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
     * Read the transactions.
     *
     * @param  ProviderTransactionReading  $reading  Reads them.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(ProviderTransactionReading $reading, LoggerInterface $log, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static function () use ($reading, $log): bool {
                self::read($reading, $log);

                return true;
            });

            return;
        }
        self::read($reading, $log);
    }

    /**
     * Read them, as whoever is acting.
     *
     * @param  ProviderTransactionReading  $reading  Reads them.
     * @param  LoggerInterface  $log  The log.
     */
    private static function read(ProviderTransactionReading $reading, LoggerInterface $log): void
    {
        $read = $reading->readAll();
        if ($read !== null && $read !== []) {
            $log->info('Payment plugins asked for their transactions', ['plugins' => count($read), 'stopped' => count(array_filter($read, static fn (?int $written): bool => $written === null))]);
        }
    }
}
