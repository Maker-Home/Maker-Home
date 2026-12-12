<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\NamedLock;
use App\Contracts\Search\SearchEngine;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use App\Support\Search\SearchGroupCount;
use App\Support\Search\SearchSources;
use App\Support\Search\SearchStateView;

/**
 * How search stands now, for an admin (docs/design.md ADM-13, R602): whether it is set up, whether the
 * engine answers, whether a run holds the claim on the copy, and for each group the records that should
 * have a document beside the documents the engine holds. It changes nothing and shows nothing of the
 * copy itself (ADM-14).
 *
 * An engine that is down is an answer: it is not working, and no group's documents can be said. It costs
 * one call to ask whether the engine answers, then for each group one call to count its documents and a
 * count of its records, read a thousand ids at a time.
 */
final readonly class SearchStateReader
{
    /** How many ids of a group's records are read at once to count them. */
    public const int COUNT_BATCH = 1000;

    /**
     * @param  SearchSources  $sources  What can be searched.
     * @param  SearchEngine  $engine  The search engine.
     * @param  NamedLock  $locks  Whether a run holds the claim on the copy.
     */
    public function __construct(
        private SearchSources $sources,
        private SearchEngine $engine,
        private NamedLock $locks,
    ) {}

    /**
     * The state now.
     */
    public function now(): SearchStateView
    {
        $setUp = $this->engine->isSetUp();
        $working = $setUp && $this->engine->checkAvailable() === true;
        $groups = [];
        foreach ($this->sources->all() as $source) {
            $documents = null;
            if ($working) {
                $size = $this->engine->count($source->collection());
                // A collection not fitted yet holds no document.
                $documents = $size instanceof Refusal ? ($size->code === RefusalCode::NotFound ? 0 : null) : $size;
            }
            $groups[] = new SearchGroupCount($source->group(), self::records($source), $documents);
        }

        return new SearchStateView($setUp, $working, $this->locks->isHeld(SearchCopy::RUN_LOCK), $groups);
    }

    /**
     * How many records of a source should have a document now.
     *
     * @param  SearchSource  $source  The source.
     */
    private static function records(SearchSource $source): int
    {
        $count = 0;
        $after = null;
        do {
            $page = $source->listIds($after, self::COUNT_BATCH);
            $count += count($page);
            $after = $page === [] ? null : $page[count($page) - 1];
        } while (count($page) === self::COUNT_BATCH);

        return $count;
    }
}
