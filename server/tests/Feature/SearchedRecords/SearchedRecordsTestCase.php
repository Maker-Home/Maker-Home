<?php

declare(strict_types=1);

namespace Tests\Feature\SearchedRecords;

use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Integrations\PluginState;
use App\Models\People\Person;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Search\SearchCopy;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchSources;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Feature\Search\SearchTestCase;
use Tests\Support\Integrations\TestPluginFolders;
use Tests\Support\Search\PeopleTestSource;

/**
 * The base of the tests of the sources of money, pages and the system's own records (docs/design.md
 * ADM-13, ADM-14, ADM-15): the search part's own base, with the real sources of those groups searched
 * beside its two test sources, each made as the part's own service provider added it, and a plugin of the
 * test's own in use, in folders of its own, for the source of plugins to find. A test makes the words it
 * searches its own, since the run's database keeps what other tests made.
 */
abstract class SearchedRecordsTestCase extends SearchTestCase
{
    /** The groups whose real sources these tests search. */
    protected const array GROUPS = [
        SearchGroup::Invoices, SearchGroup::Payments, SearchGroup::Documents, SearchGroup::Plans,
        SearchGroup::Roles, SearchGroup::Clients, SearchGroup::Plugins,
    ];

    /** The registry as the service providers filled it. */
    protected ?SearchSources $registered = null;

    /** A plugin of the test's own, in use. */
    protected InstalledPlugin $plugin;

    /** The test's plugin folders. */
    private TestPluginFolders $folders;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->folders = new TestPluginFolders;
        $this->readFolders();
        $this->plugin = $this->placeInUse();
    }

    /**
     * Search through the two test sources and the real sources of these groups, each made afresh from the
     * class the part's service provider added, so it holds what is bound now.
     *
     * @param  PeopleTestSource  $people  The source of people.
     */
    #[\Override]
    protected function useSources(PeopleTestSource $people): void
    {
        $this->registered ??= $this->app->make(SearchSources::class);
        $filled = $this->registered;
        parent::useSources($people);
        foreach (self::GROUPS as $group) {
            $registered = $filled->source($group);
            $this->assertNotNull($registered, "The part of {$group->value} adds its source.");
            $class = $registered::class;
            $this->sources->add($group, fn (): SearchSource => $this->app->make($class));
        }
        $this->listenAfresh();
    }

    /**
     * Place a plugin of the test's own in its folders and put it in use as an admin would, then make the
     * sources afresh, so the source of plugins reads the folders as they are now.
     */
    protected function placeInUse(): InstalledPlugin
    {
        $name = $this->folders->place();
        $this->readFolders();
        $installed = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                $installed = $plugin;
            }
        }
        $this->assertNotNull($installed, 'The test\'s plugin is installed.');
        $administration = $this->app->make(PluginAdministration::class);
        $changed = DB::transaction(fn (): InstalledPlugin|Refusal => $administration->changeState($installed, PluginState::InUse));
        $this->assertInstanceOf(InstalledPlugin::class, $changed);
        $this->readFolders();

        return $changed;
    }

    /**
     * Read the test's plugin folders afresh, and make the sources and the listeners again from them.
     */
    private function readFolders(): void
    {
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        if (isset($this->peopleSource)) {
            $this->useSources($this->peopleSource);
        }
        $this->listenAfresh();
    }

    /**
     * A word of this test's own, to search for, in small letters: letters only, so it is one word
     * wherever it is written.
     *
     * @param  string  $front  What it begins with.
     */
    protected function word(string $front): string
    {
        return strtolower($front).strtolower((string) preg_replace('/[^A-Za-z]/', '', $this->ids->next()->value.$this->ids->next()->value));
    }

    /**
     * Write one group's copy from its source, as a rebuild does.
     *
     * @param  SearchGroup  $group  The group.
     */
    protected function rebuilt(SearchGroup $group): void
    {
        $this->assertIsArray($this->copy()->rebuild($group));
    }

    /**
     * The part's copy.
     */
    protected function copy(): SearchCopy
    {
        return $this->app->make(SearchCopy::class);
    }

    /**
     * The source of a group, as searched.
     *
     * @param  SearchGroup  $group  The group.
     */
    protected function sourceOf(SearchGroup $group): SearchSource
    {
        $source = $this->sources->source($group);
        $this->assertNotNull($source);

        return $source;
    }

    /**
     * The document of a record the engine holds; null for none.
     *
     * @param  SearchGroup  $group  Its group.
     * @param  string  $id  The document's id.
     */
    protected function held(SearchGroup $group, string $id): ?SearchDocument
    {
        return $this->engine->documents($this->sourceOf($group)->collection()->name)[$id] ?? null;
    }

    /**
     * The document a rebuild would write of a record now; null for none.
     *
     * @param  SearchGroup  $group  Its group.
     * @param  string  $id  The record's id.
     */
    protected function wouldWrite(SearchGroup $group, string $id): ?SearchDocument
    {
        return $this->sourceOf($group)->getDocuments([$id])[0] ?? null;
    }

    /**
     * Assert that the engine holds the document of a record that a rebuild would write now.
     *
     * @param  SearchGroup  $group  Its group.
     * @param  string  $id  The record's id.
     * @param  string  $why  What the case is.
     */
    protected function assertHeldAsRebuilt(SearchGroup $group, string $id, string $why = ''): void
    {
        $held = $this->held($group, $id);
        $would = $this->wouldWrite($group, $id);
        $this->assertNotNull($held, "{$why} The engine holds the document.");
        $this->assertNotNull($would, "{$why} A rebuild would write one.");
        $this->assertSame($would->digest(), $held->digest(), "{$why} The document is what a rebuild would write.");
    }

    /**
     * Plant a document in a group's collection, as a stale or wrong copy would hold it.
     *
     * @param  SearchGroup  $group  The group.
     * @param  SearchDocument  $document  The document.
     */
    protected function plant(SearchGroup $group, SearchDocument $document): void
    {
        $this->engine->plant($this->sourceOf($group)->collection()->name, $document);
    }

    /**
     * The lines of one group in a search of every group, by id; empty where the group has none.
     *
     * @param  SearchGroup  $group  The group.
     * @param  string  $words  The words.
     * @param  array<string, string>  $caller  The caller's headers.
     * @return list<array<string, mixed>>
     */
    protected function linesOf(SearchGroup $group, string $words, array $caller): array
    {
        foreach ((array) $this->search($words, $caller)->assertStatus(200)->json('items') as $item) {
            if (is_array($item) && ($item['group'] ?? null) === $group->value) {
                /** @var list<array<string, mixed>> */
                return $item['results']['items'];
            }
        }

        return [];
    }

    /**
     * Assert that a caller finds nothing of a group by some words, in a search of every group and in
     * the group's own lines, with no further page.
     *
     * @param  SearchGroup  $group  The group.
     * @param  string  $words  The words.
     * @param  array<string, string>  $caller  The caller's headers.
     * @param  string  $why  What the case is.
     */
    protected function assertFindsNothing(SearchGroup $group, string $words, array $caller, string $why): void
    {
        $this->assertSame([], $this->linesOf($group, $words, $caller), $why);
        $this->assertSame(['items' => [], 'nextCursor' => null, 'previousCursor' => null], ApiTestCase::withoutTags($this->lines($group, $words, $caller)->assertStatus(200)->json()), $why);
    }

    /**
     * Assert that a group's source asks nothing for a caller, and draws no line of a record for them
     * when handed it, each step alone.
     *
     * @param  SearchGroup  $group  The group.
     * @param  Person  $caller  The person calling.
     * @param  string  $id  A record the copy holds.
     * @param  string  $why  What the case is.
     */
    protected function assertSourceRefuses(SearchGroup $group, Person $caller, string $id, string $why): void
    {
        $as = $this->callers->caller($caller);
        $this->assertNull($this->sourceOf($group)->getQuery($as, 'anything', 10, 0), "{$why}: nothing is asked.");
        $this->assertSame([], $this->sourceOf($group)->listLines($as, [new SearchHit($id)]), "{$why}: no line is drawn.");
    }

    /**
     * Whether any document of a group holds a word.
     *
     * @param  SearchGroup  $group  The group.
     * @param  string  $word  The word.
     */
    protected function anyDocumentHolds(SearchGroup $group, string $word): bool
    {
        $word = mb_strtolower($word);
        foreach ($this->engine->documents($this->sourceOf($group)->collection()->name) as $document) {
            if (str_contains(mb_strtolower(json_encode($document->fields, JSON_THROW_ON_ERROR)), $word)) {
                return true;
            }
        }

        return false;
    }
}
