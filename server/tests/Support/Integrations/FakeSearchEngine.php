<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\SearchCollection;
use App\Contracts\Capabilities\SearchDocument;

/**
 * What the fake search plugin keeps, in memory, and how a test makes it misbehave (docs/design.md INT-5,
 * ADM-13): each collection fitted, with its documents. The registry makes a plugin afresh for each
 * hand-out, so the memory is this one object, which a test binds in the container to share it between
 * the plugins made and read it back.
 *
 * A test can break it down, so every call throws; make each call take time, on a clock the test moves;
 * make the asks of one collection fail alone; and plant a document nobody wrote.
 */
final class FakeSearchEngine
{
    /** @var array<string, array{collection: SearchCollection, documents: array<string, SearchDocument>}> By the collection's name. */
    private array $collections = [];

    /** Whether every call throws. */
    private bool $down = false;

    /** @var ?\Closure(): void Run before every call: moves the test's clock on. */
    private ?\Closure $takeTime = null;

    /** @var array<string, true> The collections whose asks fail, by name. */
    private array $failingAsks = [];

    /** How many calls were made of it, its own test included. */
    public int $calls = 0;

    /**
     * Break it down: every call throws, as an engine that cannot be reached makes its plugin.
     */
    public function breakDown(): void
    {
        $this->down = true;
    }

    /**
     * Bring it back up.
     */
    public function mend(): void
    {
        $this->down = false;
    }

    /**
     * Make each call take time.
     *
     * @param  ?\Closure(): void  $takeTime  Moves the test's clock on by the time a call takes; null for none.
     */
    public function takeTime(?\Closure $takeTime): void
    {
        $this->takeTime = $takeTime;
    }

    /**
     * Make every ask of one collection fail, alone.
     *
     * @param  string  $collection  The collection's name.
     */
    public function failAsksOf(string $collection): void
    {
        $this->failingAsks[$collection] = true;
    }

    /**
     * Hold a document nobody wrote, in a collection fitted: a stale or wrong copy, for a test of the final check.
     *
     * @param  string  $collection  The collection's name.
     * @param  SearchDocument  $document  The document.
     *
     * @throws \LogicException When the collection is not fitted.
     */
    public function plant(string $collection, SearchDocument $document): void
    {
        if (! isset($this->collections[$collection])) {
            throw new \LogicException("The fake engine has no collection {$collection} to plant a document in.");
        }
        $this->collections[$collection]['documents'][$document->id] = $document;
    }

    /**
     * The documents a collection holds, by id; none for a collection not fitted.
     *
     * @param  string  $collection  The collection's name.
     * @return array<string, SearchDocument>
     */
    public function documents(string $collection): array
    {
        return $this->collections[$collection]['documents'] ?? [];
    }

    /**
     * The collection fitted under a name, as it was declared; null for none.
     *
     * @param  string  $collection  The collection's name.
     */
    public function collection(string $collection): ?SearchCollection
    {
        return $this->collections[$collection]['collection'] ?? null;
    }

    /**
     * Begin one call: count it, take its time and throw while it is down.
     *
     * @throws PluginFailure While it is down.
     */
    public function call(): void
    {
        $this->calls++;
        if ($this->takeTime !== null) {
            ($this->takeTime)();
        }
        if ($this->down) {
            throw new PluginFailure('The fake search engine cannot be reached.');
        }
    }

    /**
     * Whether the asks of a collection fail.
     *
     * @param  string  $collection  The collection's name.
     */
    public function asksFail(string $collection): bool
    {
        return isset($this->failingAsks[$collection]);
    }

    /**
     * Make a collection hold exactly its fields: make it, keep it, or make it again, empty.
     *
     * @param  SearchCollection  $collection  The collection as declared.
     * @return 'made'|'unchanged'|'remade'
     */
    public function fit(SearchCollection $collection): string
    {
        $held = $this->collections[$collection->name] ?? null;
        if ($held !== null && $held['collection']->fieldsDigest() === $collection->fieldsDigest()) {
            return 'unchanged';
        }
        $this->collections[$collection->name] = ['collection' => $collection, 'documents' => []];

        return $held === null ? 'made' : 'remade';
    }

    /**
     * Put a document in place of the one with its id.
     *
     * @param  string  $collection  The collection's name, fitted.
     * @param  SearchDocument  $document  The document.
     */
    public function put(string $collection, SearchDocument $document): void
    {
        $this->collections[$collection]['documents'][$document->id] = $document;
    }

    /**
     * Take documents away.
     *
     * @param  string  $collection  The collection's name, fitted.
     * @param  list<string>  $ids  Their ids.
     */
    public function take(string $collection, array $ids): void
    {
        foreach ($ids as $id) {
            unset($this->collections[$collection]['documents'][$id]);
        }
    }

    /**
     * Whether a collection is fitted, as the core declares it now.
     *
     * @param  SearchCollection  $collection  The collection as declared.
     */
    public function fitted(SearchCollection $collection): bool
    {
        return isset($this->collections[$collection->name]) && $this->collections[$collection->name]['collection']->fieldsDigest() === $collection->fieldsDigest();
    }
}
