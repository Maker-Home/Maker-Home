<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\NamedLock;
use App\Contracts\Search\SearchEngine;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\SearchGroup;
use App\Jobs\Search\RebuildSearch;
use App\Support\Refusal;
use App\Support\Search\SearchQueue;
use App\Support\Search\SearchRebuildOrder;
use Illuminate\Contracts\Bus\Dispatcher;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Orders the search copy rebuilt from the records, for an admin (docs/design.md ADM-13, R602): one job is
 * pushed, {@see RebuildSearch}, and a worker does the rebuild under the claim on the copy, as
 * `mh search rebuild` does it. The order is answered at once.
 *
 * Where search is not set up nothing is ordered. While a run holds the claim, a rebuild or the hourly
 * catch-up, the order is refused, so a person sees why nothing would happen now; the claim the job takes
 * is still what keeps two runs apart, and a second job that meets it does nothing.
 */
final readonly class SearchRebuilds
{
    /**
     * @param  SearchEngine  $engine  Whether search is set up.
     * @param  NamedLock  $locks  Whether a run holds the claim now.
     * @param  Dispatcher  $jobs  Pushes the job.
     * @param  SearchQueue  $queue  The queue it goes on.
     * @param  ClockInterface  $clock  When it was ordered.
     * @param  LoggerInterface  $log  Where the order is noted.
     */
    public function __construct(
        private SearchEngine $engine,
        private NamedLock $locks,
        private Dispatcher $jobs,
        private SearchQueue $queue,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Order a rebuild.
     *
     * @param  ?SearchGroup  $group  One group; null for every group.
     * @return SearchRebuildOrder|Refusal A refusal with code `unavailable` where search is not set up, or
     *                                    `searchRunInProgress` while a run holds the claim on the copy.
     */
    public function order(?SearchGroup $group): SearchRebuildOrder|Refusal
    {
        if (! $this->engine->isSetUp()) {
            return NoSearchEngine::refusal();
        }
        if ($this->locks->isHeld(SearchCopy::RUN_LOCK)) {
            return new Refusal(RefusalCode::SearchRunInProgress, 'The search copy is being brought up to date now. Try again when that is done.', 'Another run holds the claim on the search copy.');
        }
        $this->jobs->dispatch((new RebuildSearch($group?->value))->onQueue($this->queue->name));
        $this->log->info('A rebuild of the search copy was ordered', ['group' => $group === null ? 'all' : $group->value]);

        return new SearchRebuildOrder($group, \DateTimeImmutable::createFromInterface($this->clock->now()));
    }
}
