<?php

declare(strict_types=1);

namespace Tests\Support\Search\Broken;

use App\Contracts\Search\SearchEngine;
use Tests\Support\Search\SearchEngineConformance;

/**
 * The search engine's conformance suite run against {@see BrokenSearchEngine}, with one flaw or none,
 * so a test can run each case and see it pass for the faithful engine and fail for a broken one. It is not
 * a test of its own: nothing collects it, and the test that uses it names each case it runs.
 */
final class BrokenSearchSuite extends SearchEngineConformance
{
    /** The engine of the case being run. */
    private ?BrokenSearchEngine $current = null;

    /** How the engine is broken; null for not at all. */
    private ?BrokenSearchFlaw $flaw = null;

    /**
     * The suite against an engine broken in one way, or not at all.
     *
     * @param  non-empty-string  $case  The case to be run.
     * @param  ?BrokenSearchFlaw  $flaw  The flaw.
     */
    public static function with(string $case, ?BrokenSearchFlaw $flaw): self
    {
        $suite = new self($case);
        $suite->flaw = $flaw;

        return $suite;
    }

    /**
     * The engine, one for each case, so what the case wrote is known to it.
     */
    #[\Override]
    protected function engine(): SearchEngine
    {
        return $this->current ??= new BrokenSearchEngine($this->flaw);
    }
}
