<?php

declare(strict_types=1);

namespace Tests\Unit\Search;

use App\Contracts\Search\SearchEngine;
use Tests\Support\Search\FakeSearchEngine;
use Tests\Support\Search\FakeSearchEngineState;
use Tests\Support\Search\SearchEngineConformance;

/**
 * The fake search engine passes the search engine's conformance suite (docs/design.md ADM-13).
 */
final class FakeSearchEngineTest extends SearchEngineConformance
{
    /**
     * A fake search engine over a memory of its own.
     */
    #[\Override]
    protected function engine(): SearchEngine
    {
        return new FakeSearchEngine(new FakeSearchEngineState);
    }
}
