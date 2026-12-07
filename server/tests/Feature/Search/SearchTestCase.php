<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Contracts\Search\SearchEngine;
use App\Enums\Catalogue\SearchGroup;
use App\Http\Requests\Search\ListSearchGroupsRequest;
use App\Http\Requests\Search\ListSearchResultsRequest;
use App\Http\Requests\Search\StartSearchRebuildRequest;
use App\Services\Search\GuardedSearchEngine;
use App\Services\Search\NoSearchEngine;
use App\Support\Audit\ChangedRecordsListeners;
use App\Support\Search\SearchEngineConfiguration;
use App\Support\Search\SearchQueue;
use App\Support\Search\SearchSources;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Search\EventsTestSource;
use Tests\Support\Search\FakeSearchEngine;
use Tests\Support\Search\FakeSearchEngineState;
use Tests\Support\Search\PeopleTestSource;

/**
 * The base of the search part's own tests (docs/design.md ADM-13), on the memberships part's base: real
 * callers and the real permission function, the search engine bound as the fake in memory inside the
 * guard the server puts around the real one, and two sources of the test's own in place of the parts' real ones: people over real
 * records, and events in memory. The part's jobs go on a queue of the test's own, which the test drains.
 */
abstract class SearchTestCase extends MembershipsTestCase
{
    protected FakeSearchEngineState $engine;

    protected PeopleTestSource $peopleSource;

    protected EventsTestSource $eventsSource;

    protected SearchSources $sources;

    /** The test's own queue for the part's jobs. */
    protected string $queue;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = new FakeSearchEngineState;
        $this->app->instance(FakeSearchEngineState::class, $this->engine);
        $this->queue = 'test-'.$this->ids->next()->value;
        $this->app->instance(SearchQueue::class, new SearchQueue($this->queue));
        $this->bindEngine(new GuardedSearchEngine(new FakeSearchEngine($this->engine), $this->app->make(LoggerInterface::class)));
        $this->eventsSource = $this->app->make(EventsTestSource::class);
        $this->useSources($this->app->make(PeopleTestSource::class));
    }

    /**
     * Search through the two sources of the test's own from now on, people through the one given.
     *
     * @param  PeopleTestSource  $people  The source of people.
     */
    protected function useSources(PeopleTestSource $people): void
    {
        $this->peopleSource = $people;
        $this->sources = new SearchSources;
        $this->sources->add(SearchGroup::People, static fn (): PeopleTestSource => $people);
        $events = $this->eventsSource;
        $this->sources->add(SearchGroup::Events, static fn (): EventsTestSource => $events);
        $this->app->instance(SearchSources::class, $this->sources);
        $this->listenAfresh();
    }

    /**
     * Call an operation, and forget the form requests of the tag after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(ListSearchGroupsRequest::class);
        $this->app->forgetInstance(ListSearchResultsRequest::class);
        $this->app->forgetInstance(StartSearchRebuildRequest::class);

        return $response;
    }

    /**
     * Search every group, as a caller.
     *
     * @param  string  $words  The words.
     * @param  array<string, string>  $caller  The caller's headers.
     * @param  array<string, string|int>  $query  More of the query.
     * @return TestResponse<Response>
     */
    protected function search(string $words, array $caller, array $query = []): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/searchGroups?'.http_build_query(['search' => $words, ...$query]), null, $caller);
    }

    /**
     * One group's lines, as a caller.
     *
     * @param  SearchGroup  $group  The group.
     * @param  string  $words  The words.
     * @param  array<string, string>  $caller  The caller's headers.
     * @param  array<string, string|int>  $query  More of the query.
     * @return TestResponse<Response>
     */
    protected function lines(SearchGroup $group, string $words, array $caller, array $query = []): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/searchGroups/'.$group->value.'/results?'.http_build_query(['search' => $words, ...$query]), null, $caller);
    }

    /**
     * Let a worker take every job of this test's queue that is due now, until none is.
     */
    protected function drain(): void
    {
        $taken = 0;
        while ($this->waiting() > 0) {
            [$exitCode, $output] = $this->runCommand('queue:work', ['--queue' => $this->queue, '--once' => true, '--sleep' => 0, '--tries' => 0]);
            $this->assertSame(0, $exitCode, $output);
            $taken++;
            $this->assertLessThan(20, $taken, 'The job queue drains.');
        }
        $this->actors->actAs(FakeActorContext::person());
    }

    /**
     * How many jobs of this test's queue are due now.
     */
    protected function waiting(): int
    {
        return DB::table('jobs')->where('queue', $this->queue)->whereNull('reserved_at')->where('available_at', '<=', now()->getTimestamp())->count();
    }

    /**
     * Bind a search engine, and make the controllers and the listeners to changed records again with it.
     *
     * @param  SearchEngine  $engine  The engine.
     */
    protected function bindEngine(SearchEngine $engine): void
    {
        $this->app->instance(SearchEngine::class, $engine);
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        $this->listenAfresh();
    }

    /**
     * Bind the engine of a server with no search engine set up: its key is empty.
     */
    protected function bindNoEngine(): void
    {
        $this->bindEngine(new NoSearchEngine(SearchEngineConfiguration::KEY_VARIABLE));
    }

    /**
     * Make the listeners to changed records again when next told, so they hold what is bound now.
     */
    protected function listenAfresh(): void
    {
        (function (): void {
            $this->made = [];
        })->call($this->app->make(ChangedRecordsListeners::class));
    }
}
