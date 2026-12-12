<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Contracts\Search\SearchEngine;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Search\SearchConfigureResult;
use App\Services\Search\GuardedSearchEngine;
use App\Support\Refusal;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchField;
use App\Support\Search\SearchFound;
use App\Support\Search\SearchHeld;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchSettings;
use App\Support\Search\SearchWeight;
use App\Support\Search\SearchWriteResult;
use App\Support\Settings\SettingChecks;
use Tests\ApiTestCase;
use Tests\Support\MemoryLogger;
use Tests\Support\Search\FakeSearchEngine;
use Tests\Support\Search\FakeSearchEngineState;
use Tests\TestCase;

/**
 * The search engine as the core is handed it (docs/design.md ADM-13, D261, SEC-48): a throw and each
 * answer the interface does not allow are answered as `unavailable`, with one error in the log that holds
 * the call's name and the throw's class and nothing of the words typed or the engine's key; a refusal of
 * the engine's own is passed on as it is; whether it is set up is the engine's own; and the search's own
 * time limit is a setting held between one second and its most.
 */
final class GuardedSearchEngineTest extends TestCase
{
    /** Words typed, which no log line may hold. */
    private const string WORDS = 'privateWordsTyped';

    /** A key, which no log line may hold. */
    private const string KEY = 'theEnginesOwnKeyValue';

    private MemoryLogger $log;

    private FakeSearchEngineState $state;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->state = new FakeSearchEngineState;
    }

    public function test_an_engine_that_cannot_be_reached_is_answered_as_unavailable_with_one_error_in_the_log(): void
    {
        $guarded = new GuardedSearchEngine(new FakeSearchEngine($this->state), $this->log);
        $collection = $this->collection();
        $this->assertSame(SearchConfigureResult::Made, $guarded->configure($collection));
        $this->state->breakDown();

        $found = $guarded->search([$this->ask($collection)]);

        $this->assertInstanceOf(Refusal::class, $found);
        $this->assertSame(RefusalCode::Unavailable, $found->code);
        $this->assertSame(GuardedSearchEngine::NOT_WORKING, $found->message);
        $this->assertSame([['level' => 'error', 'message' => 'The search engine failed a call', 'context' => ['call' => 'find', 'thrown' => \RuntimeException::class]]], ApiTestCase::withoutTags($this->log->entries()), 'One error, by the call and the throw\'s class alone.');
    }

    public function test_a_throw_that_holds_the_words_and_the_key_puts_neither_in_the_log_nor_in_the_refusal(): void
    {
        $guarded = new GuardedSearchEngine($this->throwing(), $this->log);

        $found = $guarded->search([$this->ask($this->collection())]);
        $answers = $guarded->checkAvailable();

        $this->assertInstanceOf(Refusal::class, $found);
        $this->assertInstanceOf(Refusal::class, $answers);
        $this->assertCount(2, $this->log->messages('error'), 'One error for each call that threw.');
        $written = json_encode([$this->log->entries(), $found, $answers], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(self::WORDS, $written, 'No word typed is logged or answered.');
        $this->assertStringNotContainsString(self::KEY, $written, 'No key is logged or answered.');
    }

    public function test_each_answer_the_interface_does_not_allow_is_unavailable_with_one_error_each(): void
    {
        $guarded = new GuardedSearchEngine($this->nonsense(), $this->log);
        $collection = $this->collection();

        $written = $guarded->write($collection, [new SearchDocument('given', ['name' => 'Lathe'])]);
        $held = $guarded->list($collection, null, 10);
        $found = $guarded->search([$this->ask($collection)]);
        $size = $guarded->count($collection);

        foreach (['A document named that was not written is nonsense.' => $written, 'A listing out of order is nonsense.' => $held, 'One answer too few is nonsense.' => $found, 'A count below nothing is nonsense.' => $size] as $why => $answer) {
            $this->assertInstanceOf(Refusal::class, $answer, $why);
            $this->assertSame(RefusalCode::Unavailable, $answer->code, $why);
        }
        $this->assertSame(['write', 'held', 'find', 'size'], array_map(static fn (array $entry): mixed => $entry['context']['call'] ?? null, $this->log->entries()));
        $this->assertSame(['error', 'error', 'error', 'error'], array_column($this->log->entries(), 'level'));
    }

    public function test_a_refusal_of_the_engine_is_passed_on_as_it_is_and_logs_nothing(): void
    {
        $guarded = new GuardedSearchEngine(new FakeSearchEngine($this->state), $this->log);
        $never = $this->collection();

        $written = $guarded->write($never, [new SearchDocument('one', ['name' => 'Lathe'])]);

        $this->assertInstanceOf(Refusal::class, $written);
        $this->assertSame(RefusalCode::NotFound, $written->code, 'A collection not fitted is not found, as the engine said.');
        $this->assertSame([], $this->log->entries());
    }

    public function test_whether_it_is_set_up_is_the_engines_own_and_asks_the_engine_nothing(): void
    {
        $guarded = new GuardedSearchEngine(new FakeSearchEngine($this->state), $this->log);

        $this->assertTrue($guarded->isSetUp());
        $this->assertSame(0, $this->state->calls, 'Nothing is asked of the engine.');
        $this->assertTrue($guarded->checkAvailable());
    }

    public function test_the_searchs_own_time_limit_is_held_between_one_second_and_its_most(): void
    {
        $checks = $this->app->make(SettingChecks::class);

        $this->assertSame([false, true, true, false], array_map(
            static fn (int $seconds): bool => $checks->problem(SearchSettings::FIND_SECONDS, $seconds) === null,
            [0, 1, SearchSettings::MOST_FIND_SECONDS, SearchSettings::MOST_FIND_SECONDS + 1],
        ));
    }

    /**
     * An engine whose every call throws, with the words typed and a key in what it throws.
     */
    private function throwing(): SearchEngine
    {
        return new readonly class(self::WORDS, self::KEY) implements SearchEngine
        {
            /**
             * @param  string  $words  The words it throws with.
             * @param  string  $key  The key it throws with.
             */
            public function __construct(private string $words, private string $key) {}

            /**
             * Set up.
             */
            #[\Override]
            public function isSetUp(): true
            {
                return true;
            }

            /**
             * Throws.
             *
             * @throws \RuntimeException Always.
             */
            #[\Override]
            public function checkAvailable(): true
            {
                throw new \RuntimeException("Refused the key {$this->key}.");
            }

            /**
             * Throws.
             *
             * @param  SearchCollection  $collection  The collection.
             *
             * @throws \RuntimeException Always.
             */
            #[\Override]
            public function configure(SearchCollection $collection): SearchConfigureResult
            {
                throw new \RuntimeException("Failed with {$this->key}.");
            }

            /**
             * Throws.
             *
             * @param  SearchCollection  $collection  The collection.
             * @param  list<SearchDocument>  $documents  The documents.
             *
             * @throws \RuntimeException Always.
             */
            #[\Override]
            public function write(SearchCollection $collection, array $documents): SearchWriteResult
            {
                throw new \RuntimeException("Failed with {$this->key}.");
            }

            /**
             * Throws.
             *
             * @param  SearchCollection  $collection  The collection.
             * @param  list<string>  $ids  The ids.
             *
             * @throws \RuntimeException Always.
             */
            #[\Override]
            public function delete(SearchCollection $collection, array $ids): true
            {
                throw new \RuntimeException("Failed with {$this->key}.");
            }

            /**
             * Throws.
             *
             * @param  SearchCollection  $collection  The collection.
             * @param  ?string  $after  The id before.
             * @param  int  $limit  The most.
             * @return list<SearchHeld>
             *
             * @throws \RuntimeException Always.
             */
            #[\Override]
            public function list(SearchCollection $collection, ?string $after, int $limit): array
            {
                throw new \RuntimeException("Failed with {$this->key}.");
            }

            /**
             * Throws.
             *
             * @param  SearchCollection  $collection  The collection.
             *
             * @throws \RuntimeException Always.
             */
            #[\Override]
            public function count(SearchCollection $collection): int
            {
                throw new \RuntimeException("Failed with {$this->key}.");
            }

            /**
             * Throws.
             *
             * @param  list<string>  $kept  The names kept.
             *
             * @throws \RuntimeException Always.
             */
            #[\Override]
            public function deleteOthers(array $kept): int
            {
                throw new \RuntimeException("Failed with {$this->key}.");
            }

            /**
             * Throws, with the words typed.
             *
             * @param  list<SearchQuery>  $asks  The asks.
             * @return list<SearchFound>
             *
             * @throws \RuntimeException Always.
             */
            #[\Override]
            public function search(array $asks): array
            {
                throw new \RuntimeException("Could not search for {$this->words} with {$this->key}.");
            }
        };
    }

    /**
     * An engine whose answers break the interface's rules.
     */
    private function nonsense(): SearchEngine
    {
        return new readonly class implements SearchEngine
        {
            /**
             * Set up.
             */
            #[\Override]
            public function isSetUp(): true
            {
                return true;
            }

            /**
             * Answers.
             */
            #[\Override]
            public function checkAvailable(): true
            {
                return true;
            }

            /**
             * Fits.
             *
             * @param  SearchCollection  $collection  The collection.
             */
            #[\Override]
            public function configure(SearchCollection $collection): SearchConfigureResult
            {
                return SearchConfigureResult::Unchanged;
            }

            /**
             * Names a document it was not given.
             *
             * @param  SearchCollection  $collection  The collection.
             * @param  list<SearchDocument>  $documents  The documents.
             */
            #[\Override]
            public function write(SearchCollection $collection, array $documents): SearchWriteResult
            {
                return new SearchWriteResult(['notGiven' => 'Refused.']);
            }

            /**
             * Removes.
             *
             * @param  SearchCollection  $collection  The collection.
             * @param  list<string>  $ids  The ids.
             */
            #[\Override]
            public function delete(SearchCollection $collection, array $ids): true
            {
                return true;
            }

            /**
             * Lists out of order.
             *
             * @param  SearchCollection  $collection  The collection.
             * @param  ?string  $after  The id before.
             * @param  int  $limit  The most.
             * @return list<SearchHeld>
             */
            #[\Override]
            public function list(SearchCollection $collection, ?string $after, int $limit): array
            {
                return [new SearchHeld('b', 'd'), new SearchHeld('a', 'd')];
            }

            /**
             * Counts fewer than nothing.
             *
             * @param  SearchCollection  $collection  The collection.
             */
            #[\Override]
            public function count(SearchCollection $collection): int
            {
                return -1;
            }

            /**
             * Removes fewer than nothing.
             *
             * @param  list<string>  $kept  The names kept.
             */
            #[\Override]
            public function deleteOthers(array $kept): int
            {
                return -1;
            }

            /**
             * Answers one ask fewer.
             *
             * @param  list<SearchQuery>  $asks  The asks.
             * @return list<SearchFound>
             */
            #[\Override]
            public function search(array $asks): array
            {
                return [];
            }
        };
    }

    /**
     * A fresh collection of one searched name.
     */
    private function collection(): SearchCollection
    {
        return new SearchCollection('guarded'.bin2hex(random_bytes(5)), [SearchField::searchedText('name')]);
    }

    /**
     * An ask of the name, with the words no log may hold.
     *
     * @param  SearchCollection  $collection  The collection.
     */
    private function ask(SearchCollection $collection): SearchQuery
    {
        return new SearchQuery($collection, self::WORDS, [new SearchWeight('name')], [], 5);
    }
}
