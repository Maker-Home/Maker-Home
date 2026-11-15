<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Enums\Integrations\PluginState;
use App\Http\Requests\Search\ListSearchGroupsRequest;
use App\Http\Requests\Search\ListSearchLinesRequest;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Search\SearchPlugins;
use App\Support\Audit\ChangedRecordsListeners;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use App\Support\Search\SearchQueue;
use App\Support\Search\SearchSources;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakeSearchEngine;
use Tests\Support\Integrations\FakeSearchPlugin;
use Tests\Support\Integrations\TestPluginFolders;
use Tests\Support\Search\EventsTestSource;
use Tests\Support\Search\PeopleTestSource;

/**
 * The base of the search part's own tests (docs/design.md ADM-13), on the memberships part's base: real
 * callers and the real permission function, a fake search plugin of the test's own in use over a fake
 * engine in memory, and two sources of the test's own in place of the parts' real ones: people over real
 * records, and events in memory. The part's jobs go on a queue of the test's own, which the test drains.
 */
abstract class SearchTestCase extends MembershipsTestCase
{
    protected FakeSearchEngine $engine;

    protected PeopleTestSource $peopleSource;

    protected EventsTestSource $eventsSource;

    protected SearchSources $sources;

    /** The search plugin in use. */
    protected InstalledPlugin $plugin;

    /** The test's own queue for the part's jobs. */
    protected string $queue;

    private TestPluginFolders $folders;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = new FakeSearchEngine;
        $this->app->instance(FakeSearchEngine::class, $this->engine);
        $this->queue = 'test-'.$this->ids->next()->value;
        $this->app->instance(SearchQueue::class, new SearchQueue($this->queue));
        $this->folders = new TestPluginFolders;
        $this->readFolders();
        $this->plugin = $this->placeInUse();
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
        $this->app->forgetInstance(ListSearchLinesRequest::class);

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
        return $this->callOperation('GET', '/api/v1/searchGroups/'.$group->value.'/lines?'.http_build_query(['search' => $words, ...$query]), null, $caller);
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
            $this->assertLessThan(20, $taken, 'The queue drains.');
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
     * Read the test's plugin folders afresh, and forget what was made from the plugins read before.
     */
    protected function readFolders(): void
    {
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->app->forgetInstance(SearchPlugins::class);
        $this->listenAfresh();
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

    /**
     * Place a fake search plugin in the test's folders and put it in use as an admin would.
     *
     * @param  array<string, mixed>  $changes  What its manifest has beside the fake's own.
     */
    protected function placeInUse(array $changes = []): InstalledPlugin
    {
        $name = 'Search'.bin2hex(random_bytes(5));
        mkdir($this->folders->root.'/'.$name);
        file_put_contents($this->folders->root.'/'.$name.'/manifest.json', json_encode([...FakeSearchPlugin::manifest($name), ...$changes], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->readFolders();
        $installed = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                $installed = $plugin;
            }
        }
        $this->assertNotNull($installed, 'The fake search plugin is installed.');
        $administration = $this->app->make(PluginAdministration::class);
        $changed = DB::transaction(fn (): InstalledPlugin|Refusal => $administration->changeState($installed, PluginState::InUse));
        $this->assertInstanceOf(InstalledPlugin::class, $changed);
        $this->app->forgetInstance(PluginRegistry::class);
        $this->app->forgetInstance(SearchPlugins::class);
        $this->listenAfresh();

        return $changed;
    }
}
