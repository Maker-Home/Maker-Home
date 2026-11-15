<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\ChangedRecordsListener;
use App\Jobs\Search\KeepSearchDocuments;
use App\Support\Audit\ChangedRecord;
use App\Support\Search\SearchQueue;
use App\Support\Search\SearchSources;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * The search part's listener to changed records (docs/design.md ADM-13, AUD-1): just before a change
 * commits, it asks each source that watches a changed record's kind which of its documents the record
 * feeds, and pushes one job, {@see KeepSearchDocuments}, in that transaction, naming them. So the job
 * exists if and only if the change did, and a change rolled back pushes nothing. It reads and never calls
 * the engine. With no search plugin in use, or no document fed, no job is pushed.
 */
final readonly class KeepSearchCurrent implements ChangedRecordsListener
{
    /**
     * @param  SearchSources  $sources  What can be searched.
     * @param  SearchCopy  $copy  Whether a copy is kept.
     * @param  Dispatcher  $jobs  Pushes the job.
     * @param  SearchQueue  $queue  The queue it goes on.
     */
    public function __construct(
        private SearchSources $sources,
        private SearchCopy $copy,
        private Dispatcher $jobs,
        private SearchQueue $queue,
    ) {}

    /**
     * Push the job for the documents the records feed.
     *
     * @param  non-empty-list<ChangedRecord>  $records  The records changed.
     */
    #[\Override]
    public function changing(array $records): void
    {
        $fed = [];
        foreach ($records as $record) {
            foreach ($this->sources->watching($record->kind) as $source) {
                foreach ($source->fedBy($record) as $id) {
                    $fed[$source->group()->value][$id] = true;
                }
            }
        }
        if ($fed === [] || ! $this->copy->isKept()) {
            return;
        }
        $ids = array_map(static fn (array $ids): array => array_map(strval(...), array_keys($ids)), $fed);
        $this->jobs->dispatch((new KeepSearchDocuments($ids))->onQueue($this->queue->name));
    }
}
