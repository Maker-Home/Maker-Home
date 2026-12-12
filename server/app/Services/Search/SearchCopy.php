<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\NamedLock;
use App\Contracts\Search\SearchEngine;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\SearchGroup;
use App\Support\Refusal;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchCopyOutcome;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchSources;
use Psr\Log\LoggerInterface;

/**
 * Keeps the engine's copy of what can be searched in step with the records (docs/design.md ADM-13,
 * D212): the copy is never the record, and every document is asked of its source as it should be now.
 *
 * Three ways in. {@see keep()} writes the documents of some records and removes those that should have
 * none, as the job that follows a change does: run twice it leaves what one run would. {@see catchUp()}
 * makes each collection fit its declared fields, which empties one whose fields changed, then compares
 * every id and digest the engine holds with the source's, writes what is missing or different and removes
 * what has no record, so it converges an outage, an import, a lost job and a new version's fields.
 * {@see rebuild()} does the same and writes every document whatever its digest. A catch-up and a rebuild
 * hold a claim while they work, so a second run ends at once. {@see compare()} compares and writes
 * nothing.
 *
 * Where search is not set up nothing is kept: the catch-up fills the copy once it is.
 */
final readonly class SearchCopy
{
    /** The claim a catch-up or a rebuild holds while it is at work. */
    public const string RUN_LOCK = 'search.copy';

    /** How many ids, documents or held documents are read or written at once. */
    public const int BATCH = 100;

    /**
     * @param  SearchSources  $sources  What can be searched.
     * @param  SearchEngine  $engine  The search engine.
     * @param  NamedLock  $locks  The claim of a run.
     * @param  LoggerInterface  $log  Where a document the engine refused is noted.
     */
    public function __construct(
        private SearchSources $sources,
        private SearchEngine $engine,
        private NamedLock $locks,
        private LoggerInterface $log,
    ) {}

    /**
     * Whether search is set up, so that a copy is kept at all.
     */
    public function isKept(): bool
    {
        return $this->engine->isSetUp();
    }

    /**
     * Write the documents of some records of one group as they should be now, and remove the documents of
     * those that should have none. A collection not yet fitted is fitted first.
     *
     * @param  SearchGroup  $group  The group.
     * @param  list<string>  $ids  The records' public ids.
     * @return true|Refusal True also where search is not set up or no source answers the group, and
     *                      nothing is kept; a refusal with code `unavailable` when the engine cannot take
     *                      them now, so they are tried again.
     */
    public function keep(SearchGroup $group, array $ids): true|Refusal
    {
        $source = $this->sources->source($group);
        if ($source === null || $ids === [] || ! $this->isKept()) {
            return true;
        }
        $engine = $this->engine;
        $collection = $source->collection();
        $documents = $source->getDocuments(array_values(array_unique($ids)));
        $given = array_map(static fn (SearchDocument $document): string => $document->id, $documents);
        $gone = array_values(array_diff(array_unique($ids), $given));
        $done = $this->written($engine, $group, $collection, $documents);
        if ($done instanceof Refusal && $done->code === RefusalCode::NotFound) {
            $fitted = $engine->configure($collection);
            if ($fitted instanceof Refusal) {
                return $fitted;
            }
            $done = $this->written($engine, $group, $collection, $documents);
        }
        if ($done instanceof Refusal) {
            return $done;
        }
        $removed = $gone === [] ? true : $engine->delete($collection, $gone);

        // A collection not fitted holds no document to remove.
        return $removed instanceof Refusal && $removed->code !== RefusalCode::NotFound ? $removed : true;
    }

    /**
     * Bring each group's copy back in step with its records.
     *
     * @param  ?SearchGroup  $group  One group; null for every group that has a source.
     * @return list<SearchCopyOutcome>|Refusal|null Null when another run is at work, and nothing was done; a
     *                                              refusal with code `unavailable` when search is not set up or
     *                                              the engine cannot answer.
     */
    public function catchUp(?SearchGroup $group = null): array|Refusal|null
    {
        return $this->claimed(fn (SearchEngine $engine): array|Refusal => $this->run($engine, $group, true, false));
    }

    /**
     * Fit each group's collection and write every one of its documents again, and remove what has no record.
     *
     * @param  ?SearchGroup  $group  One group; null for every group that has a source.
     * @return list<SearchCopyOutcome>|Refusal|null As {@see catchUp()} answers.
     */
    public function rebuild(?SearchGroup $group = null): array|Refusal|null
    {
        return $this->claimed(fn (SearchEngine $engine): array|Refusal => $this->run($engine, $group, true, true));
    }

    /**
     * Remove the engine's collections of this system that no source declares now: what a group renamed or
     * taken away left, which still holds its copy of records though nothing reads it. A rebuild of every
     * group does this after it has written them.
     *
     * @return int|Refusal How many were removed; a refusal with code `unavailable` when search is not set up
     *                     or the engine cannot answer.
     */
    public function removeUndeclared(): int|Refusal
    {
        $engine = $this->engine();
        if ($engine instanceof Refusal) {
            return $engine;
        }

        return $engine->deleteOthers(array_map(static fn (SearchSource $source): string => $source->collection()->name, $this->sources->all()));
    }

    /**
     * Compare each group's copy with its records, writing nothing. A collection not yet fitted holds nothing.
     *
     * @return list<SearchCopyOutcome>|Refusal A refusal with code `unavailable` when search is not set up or
     *                                         the engine cannot answer.
     */
    public function compare(): array|Refusal
    {
        $engine = $this->engine();

        return $engine instanceof Refusal ? $engine : $this->run($engine, null, false, false);
    }

    /**
     * Whether the engine is up and takes the key now.
     *
     * @return true|Refusal A refusal with code `unavailable`, saying why.
     */
    public function answers(): true|Refusal
    {
        return $this->engine->checkAvailable();
    }

    /**
     * The search engine, or why there is none.
     *
     * @return SearchEngine|Refusal A refusal with code `unavailable` where search is not set up.
     */
    private function engine(): SearchEngine|Refusal
    {
        return $this->isKept() ? $this->engine : NoSearchEngine::refusal();
    }

    /**
     * A run under the claim, with the engine.
     *
     * @param  \Closure(SearchEngine): (list<SearchCopyOutcome>|Refusal)  $work  The run.
     * @return list<SearchCopyOutcome>|Refusal|null Null when the claim is held by another run.
     */
    private function claimed(\Closure $work): array|Refusal|null
    {
        $engine = $this->engine();
        if ($engine instanceof Refusal) {
            return $engine;
        }
        if (! $this->locks->acquireForSession(self::RUN_LOCK, 0)) {
            $this->log->info('Another run that keeps the search copy is at work, so this one does nothing');

            return null;
        }
        try {
            return $work($engine);
        } finally {
            $this->locks->releaseForSession(self::RUN_LOCK);
        }
    }

    /**
     * Compare each group, and write where asked.
     *
     * @param  SearchEngine  $engine  The engine.
     * @param  ?SearchGroup  $group  One group; null for every group.
     * @param  bool  $write  Whether to fit, write and remove, or only compare.
     * @param  bool  $everything  Whether to write every document, the same or not.
     * @return list<SearchCopyOutcome>|Refusal
     */
    private function run(SearchEngine $engine, ?SearchGroup $group, bool $write, bool $everything): array|Refusal
    {
        $outcomes = [];
        foreach ($this->sources->all() as $source) {
            if ($group !== null && $source->group() !== $group) {
                continue;
            }
            $outcome = $this->runOne($engine, $source, $write, $everything);
            if ($outcome instanceof Refusal) {
                return $outcome;
            }
            $outcomes[] = $outcome;
        }

        return $outcomes;
    }

    /**
     * Compare one group, and write where asked.
     *
     * @param  SearchEngine  $engine  The engine.
     * @param  SearchSource  $source  The group's source.
     * @param  bool  $write  Whether to fit, write and remove.
     * @param  bool  $everything  Whether to write every document.
     */
    private function runOne(SearchEngine $engine, SearchSource $source, bool $write, bool $everything): SearchCopyOutcome|Refusal
    {
        $collection = $source->collection();
        $fit = null;
        if ($write) {
            $fit = $engine->configure($collection);
            if ($fit instanceof Refusal) {
                return $fit;
            }
        }
        $held = $this->heldDigests($engine, $collection);
        if ($held instanceof Refusal) {
            return $held;
        }
        $heldCount = count($held);
        $ids = [];
        $after = null;
        do {
            $page = $source->listIds($after, self::BATCH);
            foreach ($page as $id) {
                $ids[$id] = true;
            }
            $after = $page === [] ? null : $page[count($page) - 1];
        } while (count($page) === self::BATCH);
        $missing = $different = $extra = $written = $removed = $failed = 0;
        foreach (array_chunk(array_map(strval(...), array_keys($ids)), self::BATCH) as $batch) {
            $documents = $source->getDocuments($batch);
            $toWrite = [];
            $given = [];
            foreach ($documents as $document) {
                $given[$document->id] = true;
                $digest = $held[$document->id] ?? null;
                if ($digest === null) {
                    $missing++;
                } elseif ($digest !== $document->digest()) {
                    $different++;
                } elseif (! $everything) {
                    continue;
                }
                $toWrite[] = $document;
            }
            // An id whose record should have no document after all, as one merged meanwhile.
            $gone = array_values(array_filter($batch, static fn (string $id): bool => ! isset($given[$id]) && isset($held[$id])));
            foreach ($batch as $id) {
                unset($held[$id]);
            }
            $extra += count($gone);
            if (! $write) {
                continue;
            }
            $done = $this->written($engine, $source->group(), $collection, $toWrite);
            if ($done instanceof Refusal) {
                return $done;
            }
            $written += count($toWrite) - $done;
            $failed += $done;
            $removedNow = $this->removed($engine, $collection, $gone);
            if ($removedNow instanceof Refusal) {
                return $removedNow;
            }
            $removed += $removedNow;
        }
        $extra += count($held);
        if ($write) {
            $removedNow = $this->removed($engine, $collection, array_map(strval(...), array_keys($held)));
            if ($removedNow instanceof Refusal) {
                return $removedNow;
            }
            $removed += $removedNow;
        }

        return new SearchCopyOutcome($source->group(), $fit, count($ids), $heldCount, $missing, $different, $extra, $written, $removed, $failed);
    }

    /**
     * The digest of every document a collection holds, by its id. A collection not fitted holds none.
     *
     * @param  SearchEngine  $engine  The engine.
     * @param  SearchCollection  $collection  The collection.
     * @return array<string, string>|Refusal A refusal with code `unavailable` when the engine cannot list now.
     */
    private function heldDigests(SearchEngine $engine, SearchCollection $collection): array|Refusal
    {
        $held = [];
        $after = null;
        do {
            $page = $engine->list($collection, $after, self::BATCH);
            if ($page instanceof Refusal) {
                return $page->code === RefusalCode::NotFound ? [] : $page;
            }
            foreach ($page as $one) {
                $held[$one->id] = $one->digest;
            }
            $after = $page === [] ? null : $page[count($page) - 1]->id;
        } while (count($page) === self::BATCH);

        return $held;
    }

    /**
     * Write documents, a batch at a time, and note each the engine refused.
     *
     * @param  SearchEngine  $engine  The engine.
     * @param  SearchGroup  $group  Their group, for the log.
     * @param  SearchCollection  $collection  The collection.
     * @param  list<SearchDocument>  $documents  The documents.
     * @return int|Refusal How many the engine refused; a refusal with code `notFound` for a collection not
     *                     fitted, `unavailable` when the engine cannot take them now.
     */
    private function written(SearchEngine $engine, SearchGroup $group, SearchCollection $collection, array $documents): int|Refusal
    {
        $refused = 0;
        foreach (array_chunk($documents, self::BATCH) as $batch) {
            $done = $engine->write($collection, $batch);
            if ($done instanceof Refusal) {
                return $done;
            }
            foreach ($done->refused as $id => $why) {
                $refused++;
                $this->log->warning('The search engine refused a document, which is left to the next catch-up', ['group' => $group->value, 'documentId' => (string) $id, 'why' => $why]);
            }
        }

        return $refused;
    }

    /**
     * Remove documents, a batch at a time.
     *
     * @param  SearchEngine  $engine  The engine.
     * @param  SearchCollection  $collection  The collection.
     * @param  list<string>  $ids  The ids.
     * @return int|Refusal How many were removed; a refusal with code `unavailable` when the engine cannot now.
     */
    private function removed(SearchEngine $engine, SearchCollection $collection, array $ids): int|Refusal
    {
        foreach (array_chunk($ids, self::BATCH) as $batch) {
            $done = $engine->delete($collection, $batch);
            if ($done instanceof Refusal) {
                return $done;
            }
        }

        return count($ids);
    }
}
