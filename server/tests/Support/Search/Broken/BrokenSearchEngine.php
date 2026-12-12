<?php

declare(strict_types=1);

namespace Tests\Support\Search\Broken;

use App\Contracts\Search\SearchEngine;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Search\SearchConditionType;
use App\Enums\Search\SearchConfigureResult;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchCondition;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchFound;
use App\Support\Search\SearchHeld;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchWriteResult;
use Tests\Support\Search\FakeSearchEngine;
use Tests\Support\Search\FakeSearchEngineState;

/**
 * The fake search engine broken on purpose in one way, or in none, so the search engine's conformance
 * suite can be shown to fail each rule it holds ({@see BrokenSearchFlaw}). It passes each call to a fake of
 * its own and bends the call or the answer as its flaw says.
 */
final class BrokenSearchEngine implements SearchEngine
{
    /** The engine the fake keeps its documents in. */
    private readonly FakeSearchEngineState $engine;

    /** The fake. */
    private readonly FakeSearchEngine $inner;

    /** @var array<string, SearchCollection> Each collection as first fitted, by name. */
    private array $first = [];

    /** @var array<string, int> How many documents were removed from each collection, by name. */
    private array $removed = [];

    /**
     * @param  ?BrokenSearchFlaw  $flaw  How it is broken; null for not at all.
     */
    public function __construct(private readonly ?BrokenSearchFlaw $flaw)
    {
        $this->engine = new FakeSearchEngineState;
        $this->inner = new FakeSearchEngine($this->engine);
    }

    /**
     * It is set up, unbroken.
     */
    #[\Override]
    public function isSetUp(): true
    {
        return $this->inner->isSetUp();
    }

    /**
     * Whether it answers, unbroken.
     */
    #[\Override]
    public function checkAvailable(): true
    {
        return $this->inner->checkAvailable();
    }

    /**
     * Fit a collection, as its flaw says.
     *
     * @param  SearchCollection  $collection  The collection.
     */
    #[\Override]
    public function configure(SearchCollection $collection): SearchConfigureResult
    {
        if ($this->flaw === BrokenSearchFlaw::KeepsOldFields && isset($this->first[$collection->name])) {
            return $this->inner->configure($this->first[$collection->name]);
        }
        $this->first[$collection->name] ??= $collection;
        $fitted = $this->inner->configure($collection);
        if ($this->flaw === BrokenSearchFlaw::RefitsAlways && $fitted === SearchConfigureResult::Unchanged) {
            $this->engine->take($collection->name, array_map(strval(...), array_keys($this->engine->documents($collection->name))));

            return SearchConfigureResult::Remade;
        }

        return $fitted;
    }

    /**
     * Write documents, as its flaw says.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  list<SearchDocument>  $documents  The documents.
     */
    #[\Override]
    public function write(SearchCollection $collection, array $documents): SearchWriteResult|Refusal
    {
        $collection = $this->asFitted($collection);
        if ($this->flaw === BrokenSearchFlaw::KeepsTheFirstWrite) {
            $documents = array_values(array_filter($documents, fn (SearchDocument $document): bool => ! isset($this->engine->documents($collection->name)[$document->id])));
        }
        $written = $this->inner->write($collection, $documents);

        return $this->flaw === BrokenSearchFlaw::NamesNoRefusal && $written instanceof SearchWriteResult ? new SearchWriteResult : $written;
    }

    /**
     * Remove documents, as its flaw says.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  list<string>  $ids  The ids.
     */
    #[\Override]
    public function delete(SearchCollection $collection, array $ids): true|Refusal
    {
        $collection = $this->asFitted($collection);
        $held = array_map(strval(...), array_keys($this->engine->documents($collection->name)));
        if ($this->flaw === BrokenSearchFlaw::RefusesRemovingUnknown && array_diff($ids, $held) !== []) {
            return StandardRefusals::notFound();
        }
        $removed = $this->inner->delete($collection, $ids);
        if ($removed === true) {
            $this->removed[$collection->name] = ($this->removed[$collection->name] ?? 0) + count(array_intersect(array_unique($ids), $held));
        }

        return $removed;
    }

    /**
     * Count what a collection holds, as its flaw says.
     *
     * @param  SearchCollection  $collection  The collection.
     */
    #[\Override]
    public function count(SearchCollection $collection): int|Refusal
    {
        $collection = $this->asFitted($collection);
        $size = $this->inner->count($collection);
        if ($this->flaw !== BrokenSearchFlaw::CountsRemoved || $size instanceof Refusal) {
            return $size;
        }

        return $size + ($this->removed[$collection->name] ?? 0);
    }

    /**
     * Remove the collections no source declares, as the fake does.
     *
     * @param  list<string>  $kept  The names of the collections declared now.
     */
    #[\Override]
    public function deleteOthers(array $kept): int
    {
        return $this->inner->deleteOthers($kept);
    }

    /**
     * List what is held, as its flaw says.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<SearchHeld>|Refusal
     */
    #[\Override]
    public function list(SearchCollection $collection, ?string $after, int $limit): array|Refusal
    {
        $collection = $this->asFitted($collection);
        if ($this->flaw !== BrokenSearchFlaw::ListsAllButTheLast) {
            return $this->inner->list($collection, $after, $limit);
        }
        $all = $this->inner->list($collection, null, 100_000);
        if ($all instanceof Refusal) {
            return $all;
        }
        array_pop($all);
        $after ??= '';

        return array_slice(array_values(array_filter($all, static fn (SearchHeld $one): bool => strcmp($one->id, $after) > 0)), 0, $limit);
    }

    /**
     * Answer asks, as its flaw says.
     *
     * @param  list<SearchQuery>  $asks  The asks.
     * @return list<SearchFound|Refusal>|Refusal
     */
    #[\Override]
    public function search(array $asks): array|Refusal
    {
        $answers = [];
        foreach ($asks as $ask) {
            $answers[] = $this->findOne($ask);
        }
        if ($this->flaw === BrokenSearchFlaw::OneFailureFailsAll && array_filter($answers, static fn (SearchFound|Refusal $one): bool => $one instanceof Refusal) !== []) {
            return new Refusal(RefusalCode::Unavailable, 'The search could not be answered.', 'One ask failed, so all did.');
        }

        return $answers;
    }

    /**
     * Answer one ask, as its flaw says.
     *
     * @param  SearchQuery  $ask  The ask.
     */
    private function findOne(SearchQuery $ask): SearchFound|Refusal
    {
        $conditions = $ask->conditions;
        if ($this->flaw === BrokenSearchFlaw::WordsLoosenConditions && preg_match('/[|&:=`"\'()]/', $ask->words) === 1) {
            $conditions = [];
        }
        if ($this->flaw === BrokenSearchFlaw::AboveIsAtLeast) {
            $conditions = array_map(static fn (SearchCondition $condition): SearchCondition => $condition->type === SearchConditionType::Above && is_int($condition->value)
                ? SearchCondition::above($condition->field, $condition->value - 1) : $condition, $conditions);
        }
        if ($this->flaw === BrokenSearchFlaw::BackslashLoosens) {
            foreach ($conditions as $place => $condition) {
                if (array_filter(is_array($condition->value) ? $condition->value : [$condition->value], static fn (string|int|bool $value): bool => is_string($value) && str_contains($value, '\\')) !== []) {
                    $conditions = array_slice($conditions, 0, $place + 1);

                    break;
                }
            }
        }
        if ($this->flaw === BrokenSearchFlaw::ExclusionsFindEverything && preg_match('/^\s*(-\S+\s*)+$/', $ask->words) === 1) {
            $ids = array_map(strval(...), array_keys($this->engine->documents($ask->collection->name)));

            return new SearchFound(array_map(static fn (string $id): SearchHit => new SearchHit($id), array_slice($ids, 0, $ask->limit)), count($ids) > $ask->limit);
        }
        $asked = new SearchQuery($this->asFitted($ask->collection), $ask->words, $ask->weights, $conditions, $ask->limit, $ask->offset);
        $answer = $this->inner->search([$asked])[0];
        if ($this->flaw === BrokenSearchFlaw::AnswersEveryCollection && $answer instanceof SearchFound) {
            $hits = $answer->hits;
            foreach ($this->first as $other) {
                if ($other->name === $ask->collection->name || ! $this->engine->fitted($other)) {
                    continue;
                }
                $more = $this->inner->search([new SearchQuery($other, $ask->words, $ask->weights, [], $ask->limit)])[0];
                $hits = [...$hits, ...($more instanceof SearchFound ? $more->hits : [])];
            }

            return new SearchFound($hits, $answer->more);
        }
        if ($this->flaw === BrokenSearchFlaw::NeverMore && $answer instanceof SearchFound) {
            return new SearchFound($answer->hits, false);
        }

        return $answer;
    }

    /**
     * The collection as the fake holds it: the one first fitted, where the flaw keeps the old fields.
     *
     * @param  SearchCollection  $collection  The collection as declared.
     */
    private function asFitted(SearchCollection $collection): SearchCollection
    {
        return $this->flaw === BrokenSearchFlaw::KeepsOldFields ? ($this->first[$collection->name] ?? $collection) : $collection;
    }
}
