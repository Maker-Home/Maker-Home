<?php

declare(strict_types=1);

namespace Tests\Support\Search;

use App\Support\Search\SearchCollection;
use App\Support\Search\SearchDocument;

/**
 * What the fake search engine keeps, in memory, and how a test makes it misbehave (docs/design.md ADM-13):
 * each collection fitted, with its documents. The memory is this one object, which a test binds in the
 * container to share it between the fakes made and read it back.
 *
 * A test can break it down, so every call throws; make the asks of one collection fail alone; and plant a
 * document nobody wrote.
 */
final class FakeSearchEngineState
{
    /** @var array<string, array{collection: SearchCollection, documents: array<string, SearchDocument>}> By the collection's name. */
    private array $collections = [];

    /** Whether every call throws. */
    private bool $down = false;

    /** @var array<string, int> The collections whose asks fail, by name, each with the offset from which its asks fail. */
    private array $failingAsks = [];

    /** How many calls were made of it, its own test included. */
    public int $calls = 0;

    /**
     * Break it down: every call throws, as an engine that cannot be reached makes the code that calls it.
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
     * Make the asks of one collection fail, alone: every one, or those from an offset on, as an engine that
     * answers a first window and then goes down.
     *
     * @param  string  $collection  The collection's name.
     * @param  int  $from  The offset from which its asks fail; nought for every one.
     */
    public function failAsksOf(string $collection, int $from = 0): void
    {
        $this->failingAsks[$collection] = $from;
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
     * Begin one call: count it, and throw while it is down.
     *
     * @throws \RuntimeException While it is down.
     */
    public function call(): void
    {
        $this->calls++;
        if ($this->down) {
            throw new \RuntimeException('The fake search engine cannot be reached.');
        }
    }

    /**
     * Whether an ask of a collection fails.
     *
     * @param  string  $collection  The collection's name.
     * @param  int  $offset  The ask's offset.
     */
    public function asksFail(string $collection, int $offset = 0): bool
    {
        return isset($this->failingAsks[$collection]) && $offset >= $this->failingAsks[$collection];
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

    /**
     * Remove every collection but those named.
     *
     * @param  list<string>  $kept  The names to keep.
     * @return int How many were removed.
     */
    public function removeOthers(array $kept): int
    {
        $others = array_diff(array_keys($this->collections), $kept);
        foreach ($others as $name) {
            unset($this->collections[$name]);
        }

        return count($others);
    }
}
