<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Services\Search\SearchCopy;
use App\Support\Refusal;

/**
 * A chapter of the sample set: the search engine of a development site, given its copy of the records
 * just loaded, so the site can search at once (docs/design.md ADM-13, D261). It sets nothing up: the
 * engine is set up where the server's environment gives its host and its key, as the development file
 * does, and a test run and a host with no engine have none. It makes no record. What it did is said in
 * one line of the load's output.
 */
final class SearchSamples implements SampleChapterOutside
{
    /** What the load's line says it did. */
    private string $did = 'search: not set up, since this machine has no search engine';

    /**
     * @param  SearchCopy  $copy  Builds the engine's copy of the records.
     */
    public function __construct(
        private readonly SearchCopy $copy,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'search';
    }

    /**
     * What it did.
     */
    #[\Override]
    public function words(): string
    {
        return $this->did;
    }

    /**
     * Nothing at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Nothing through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Nothing as the load catches up.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Build the engine's copy from the records whole, after the walk, so nothing of the walk is sent to
     * the engine one record at a time; nothing where search is not set up.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function outside(SampleContext $context): int
    {
        if (! $this->copy->isKept()) {
            return 0;
        }
        $built = $this->copy->rebuild();
        $this->did = match (true) {
            $built instanceof Refusal => "search: set up, and its copy could not be built: {$built->message} Run mh search rebuild once the engine answers.",
            $built === null => 'search: set up, and another run is building its copy now',
            default => 'search: set up, and its copy of the records is built',
        };

        return 0;
    }
}
