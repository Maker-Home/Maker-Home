<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance\Broken;

use App\Contracts\Capabilities\SearchAsk;
use App\Contracts\Capabilities\SearchCollection;
use App\Contracts\Capabilities\SearchCondition;
use App\Contracts\Capabilities\SearchDocument;
use App\Contracts\Capabilities\SearchFound;
use App\Contracts\Capabilities\SearchHeld;
use App\Contracts\Capabilities\SearchInterface;
use App\Contracts\Capabilities\SearchWritten;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\SearchConditionKind;
use App\Enums\Integrations\SearchFitOutcome;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Tests\Support\Integrations\FakeSearchEngine;
use Tests\Support\Integrations\FakeSearchPlugin;

/**
 * The fake search plugin broken on purpose in one way, or in none, so the search interface's conformance
 * suite can be shown to fail each rule it holds ({@see BrokenSearchFlaw}). It passes each call to a fake of
 * its own and bends the call or the answer as its flaw says.
 */
final class BrokenSearchPlugin implements SearchInterface
{
    /** The engine the fake keeps its documents in. */
    private readonly FakeSearchEngine $engine;

    /** The fake. */
    private readonly FakeSearchPlugin $inner;

    /** @var array<string, SearchCollection> Each collection as first fitted, by name. */
    private array $first = [];

    /**
     * @param  ?BrokenSearchFlaw  $flaw  How it is broken; null for not at all.
     */
    public function __construct(private readonly ?BrokenSearchFlaw $flaw)
    {
        $this->engine = new FakeSearchEngine;
        $this->inner = new FakeSearchPlugin($this->engine);
    }

    /**
     * Its own test, unbroken.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        return $this->inner->selfTest();
    }

    /**
     * Fit a collection, as its flaw says.
     *
     * @param  SearchCollection  $collection  The collection.
     */
    #[\Override]
    public function fit(SearchCollection $collection): SearchFitOutcome
    {
        if ($this->flaw === BrokenSearchFlaw::KeepsOldFields && isset($this->first[$collection->name])) {
            return $this->inner->fit($this->first[$collection->name]);
        }
        $this->first[$collection->name] ??= $collection;
        $fitted = $this->inner->fit($collection);
        if ($this->flaw === BrokenSearchFlaw::RefitsAlways && $fitted === SearchFitOutcome::Unchanged) {
            $this->engine->take($collection->name, array_map(strval(...), array_keys($this->engine->documents($collection->name))));

            return SearchFitOutcome::Remade;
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
    public function write(SearchCollection $collection, array $documents): SearchWritten|Refusal
    {
        $collection = $this->asFitted($collection);
        if ($this->flaw === BrokenSearchFlaw::KeepsTheFirstWrite) {
            $documents = array_values(array_filter($documents, fn (SearchDocument $document): bool => ! isset($this->engine->documents($collection->name)[$document->id])));
        }
        $written = $this->inner->write($collection, $documents);

        return $this->flaw === BrokenSearchFlaw::NamesNoRefusal && $written instanceof SearchWritten ? new SearchWritten : $written;
    }

    /**
     * Remove documents, as its flaw says.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  list<string>  $ids  The ids.
     */
    #[\Override]
    public function remove(SearchCollection $collection, array $ids): true|Refusal
    {
        $collection = $this->asFitted($collection);
        if ($this->flaw === BrokenSearchFlaw::RefusesRemovingUnknown && array_diff($ids, array_map(strval(...), array_keys($this->engine->documents($collection->name)))) !== []) {
            return StandardRefusals::notFound();
        }

        return $this->inner->remove($collection, $ids);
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
    public function held(SearchCollection $collection, ?string $after, int $limit): array|Refusal
    {
        $collection = $this->asFitted($collection);
        if ($this->flaw !== BrokenSearchFlaw::ListsAllButTheLast) {
            return $this->inner->held($collection, $after, $limit);
        }
        $all = $this->inner->held($collection, null, 100_000);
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
     * @param  list<SearchAsk>  $asks  The asks.
     * @return list<SearchFound|Refusal>|Refusal
     */
    #[\Override]
    public function find(array $asks): array|Refusal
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
     * A narrow key, unbroken.
     *
     * @param  string  $firstKey  The first key.
     */
    #[\Override]
    public function narrowKey(#[\SensitiveParameter] string $firstKey): string
    {
        return $this->inner->narrowKey($firstKey);
    }

    /**
     * Answer one ask, as its flaw says.
     *
     * @param  SearchAsk  $ask  The ask.
     */
    private function findOne(SearchAsk $ask): SearchFound|Refusal
    {
        $conditions = $ask->conditions;
        if ($this->flaw === BrokenSearchFlaw::WordsLoosenConditions && preg_match('/[|&:=`"\'()]/', $ask->words) === 1) {
            $conditions = [];
        }
        if ($this->flaw === BrokenSearchFlaw::AboveIsAtLeast) {
            $conditions = array_map(static fn (SearchCondition $condition): SearchCondition => $condition->kind === SearchConditionKind::Above && is_int($condition->value)
                ? SearchCondition::above($condition->field, $condition->value - 1) : $condition, $conditions);
        }
        $asked = new SearchAsk($this->asFitted($ask->collection), $ask->words, $ask->weights, $conditions, $ask->limit, $ask->offset);
        $answer = $this->inner->find([$asked])[0];
        if ($this->flaw === BrokenSearchFlaw::AnswersEveryCollection && $answer instanceof SearchFound) {
            $hits = $answer->hits;
            foreach ($this->first as $other) {
                if ($other->name === $ask->collection->name || ! $this->engine->fitted($other)) {
                    continue;
                }
                $more = $this->inner->find([new SearchAsk($other, $ask->words, $ask->weights, [], $ask->limit)])[0];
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
