<?php

declare(strict_types=1);

namespace App\Jobs\Accounting;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Accounting\AccountingExport;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Posts the records of money that wait to the books, and retries the postings that failed once their time
 * has come (docs/design.md PAY-15, W-150): {@see AccountingExport::run()}. It decides nothing derived: what
 * waits is worked out from the records at each run. A run started while another is at work finds the first's
 * lock and posts nothing. The accounting part's service provider schedules it every five minutes; it takes no
 * parameters, so a person may also run it by hand.
 */
final readonly class PostAccountingRecords implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'accounting.postRecords';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Posts each payment, refund, credit and payment to a person recorded since the first day posted to the accounting plugin, and retries what failed.';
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
     * Post what waits.
     *
     * @param  AccountingExport  $export  Posts.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: the system, where nobody is set, since a posting writes the plugin's store.
     */
    public function handle(AccountingExport $export, LoggerInterface $log, ActorContext $actors): void
    {
        $run = static function () use ($export, $log): bool {
            $posted = $export->run();
            if ($posted !== null && $posted > 0) {
                $log->info('Records posted to the books', ['posted' => $posted]);
            }

            return true;
        };
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), $run);

            return;
        }
        $run();
    }
}
