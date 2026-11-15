<?php

declare(strict_types=1);

namespace App\Jobs\Search;

use App\Contracts\Scheduling\SchedulableJob;
use App\Services\Search\SearchCopy;
use App\Support\Refusal;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Brings the engine's copy of what can be searched back in step with the records (docs/design.md ADM-13,
 * D212): for each group it makes the collection fit its declared fields, remaking and refilling one that
 * does not, then writes what is missing or different and removes what has no record. So it converges an
 * outage, an import, a lost job and a new version's fields. It decides nothing and writes no record.
 *
 * The search part's service provider schedules it hourly; it takes no parameters, so a person may also
 * schedule it, or run it with `mh search catch-up`. It runs in the tick and calls the engine there, under
 * a claim: a run started while another is at work ends at once. With no search plugin in use it does
 * nothing.
 */
final readonly class CatchUpSearch implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'search.catchUp';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Brings the search engine\'s copy back in step with the records: writes what is missing or changed and removes what has no record.';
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
     * Catch up, where a search plugin is in use.
     *
     * @param  SearchCopy  $copy  Keeps the copy.
     * @param  LoggerInterface  $log  The log.
     *
     * @throws \RuntimeException When the engine cannot answer, so the run is recorded as failed.
     */
    public function handle(SearchCopy $copy, LoggerInterface $log): void
    {
        if (! $copy->isKept()) {
            return;
        }
        $outcomes = $copy->catchUp();
        if ($outcomes instanceof Refusal) {
            throw new \RuntimeException("The search copy could not be brought in step: {$outcomes->message}");
        }
        foreach ($outcomes ?? [] as $outcome) {
            if ($outcome->differed() || $outcome->failed > 0) {
                $log->info('The search copy of a group was brought in step', ['group' => $outcome->group->value, 'written' => $outcome->written, 'removed' => $outcome->removed, 'failed' => $outcome->failed]);
            }
        }
    }
}
