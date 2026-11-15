<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\SearchAsk;
use App\Contracts\Capabilities\SearchCollection;
use App\Contracts\Capabilities\SearchDocument;
use App\Contracts\Capabilities\SearchFound;
use App\Contracts\Capabilities\SearchHeld;
use App\Contracts\Capabilities\SearchInterface;
use App\Contracts\Capabilities\SearchWritten;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Enums\Integrations\SearchAbility;
use App\Enums\Integrations\SearchFitOutcome;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use App\Support\Search\SearchSettings;

/**
 * A search plugin as the core is handed it (docs/design.md INT-11, ADM-13, SEC-48): every call goes
 * through the guard, so a throw, a call past its time or an answer the contract does not allow is a
 * recorded fault, answered as `unavailable`; and a call of an ability the plugin does not declare is never
 * made. Finding answers a person who waits, so it is held to the search's own limit,
 * `searchFindSeconds`; every other call to the ordinary limit of a plugin call.
 *
 * Beyond the value objects' own rules, an answer is nonsense when a write names a document refused that
 * was not written, a listing holds more than asked or is not in the byte order of its ids after the one
 * given, a find answers another number of asks than it was given, or an ask answers more documents than
 * its limit. Nothing here can tell an id of another collection from one of its own: that is the
 * conformance suite's to hold.
 */
final readonly class GuardedSearchPlugin implements SearchInterface
{
    /**
     * @param  PluginGuard  $guard  The boundary.
     * @param  InstalledPlugin  $plugin  Which plugin it is.
     * @param  SearchInterface  $inner  The plugin itself.
     */
    public function __construct(
        private PluginGuard $guard,
        private InstalledPlugin $plugin,
        private SearchInterface $inner,
    ) {}

    /**
     * Which plugin it is, as it was handed out.
     */
    public function installed(): InstalledPlugin
    {
        return $this->plugin;
    }

    /**
     * The plugin's own test, guarded.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome|Refusal
    {
        return $this->guard->call($this->plugin, 'searchInterface.selfTest', fn (): SelfTestOutcome|Refusal => $this->inner->selfTest(), static fn (mixed $answer): bool => $answer instanceof SelfTestOutcome);
    }

    /**
     * Fit a collection, guarded.
     *
     * @param  SearchCollection  $collection  The collection.
     */
    #[\Override]
    public function fit(SearchCollection $collection): SearchFitOutcome|Refusal
    {
        return $this->guard->call($this->plugin, 'searchInterface.fit', fn (): SearchFitOutcome|Refusal => $this->inner->fit($collection), static fn (mixed $answer): bool => $answer instanceof SearchFitOutcome);
    }

    /**
     * Write documents, guarded. A document named refused that was not written is nonsense.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  list<SearchDocument>  $documents  The documents.
     *
     * @throws \InvalidArgumentException When a document's id is given twice, which no caller does.
     */
    #[\Override]
    public function write(SearchCollection $collection, array $documents): SearchWritten|Refusal
    {
        $ids = array_map(static fn (SearchDocument $document): string => $document->id, $documents);
        if (count($ids) !== count(array_unique($ids))) {
            throw new \InvalidArgumentException('A write gives each document once.');
        }

        return $this->guard->call(
            $this->plugin,
            'searchInterface.write',
            fn (): SearchWritten|Refusal => $this->inner->write($collection, $documents),
            static fn (mixed $answer): bool => $answer instanceof SearchWritten && array_diff(array_map(strval(...), array_keys($answer->refused)), $ids) === [],
        );
    }

    /**
     * Remove documents, guarded.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  list<string>  $ids  The ids.
     */
    #[\Override]
    public function remove(SearchCollection $collection, array $ids): true|Refusal
    {
        return $this->guard->call($this->plugin, 'searchInterface.remove', fn (): true|Refusal => $this->inner->remove($collection, $ids), static fn (mixed $answer): bool => $answer === true);
    }

    /**
     * List what is held, guarded: no more than asked, each after the one given and in the byte order of its id.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<SearchHeld>|Refusal
     */
    #[\Override]
    public function held(SearchCollection $collection, ?string $after, int $limit): array|Refusal
    {
        return $this->guard->call(
            $this->plugin,
            'searchInterface.held',
            fn (): array|Refusal => $this->inner->held($collection, $after, $limit),
            static fn (mixed $answer): bool => is_array($answer) && self::inOrder($answer, $after, $limit),
        );
    }

    /**
     * Answer asks, guarded and held to the search's own limit: one answer for each ask, each found ask no
     * longer than its limit.
     *
     * @param  list<SearchAsk>  $asks  The asks.
     * @return list<SearchFound|Refusal>|Refusal
     *
     * @throws \InvalidArgumentException When no ask is given, which no caller does.
     */
    #[\Override]
    public function find(array $asks): array|Refusal
    {
        if ($asks === []) {
            throw new \InvalidArgumentException('A find gives at least one ask.');
        }

        return $this->guard->call(
            $this->plugin,
            'searchInterface.find',
            fn (): array|Refusal => $this->inner->find($asks),
            static fn (mixed $answer): bool => is_array($answer) && self::answers($answer, $asks),
            SearchSettings::FIND_SECONDS,
        );
    }

    /**
     * Make a narrow key, guarded. The first key is never logged, and nor is the answer.
     *
     * @param  string  $firstKey  The engine's first key.
     *
     * @throws \LogicException When the plugin does not declare it makes a narrow key.
     */
    #[\Override]
    public function narrowKey(#[\SensitiveParameter] string $firstKey): string|Refusal
    {
        if (! $this->plugin->can(SearchAbility::MakesNarrowKey)) {
            throw new \LogicException("The plugin {$this->plugin->name()} does not declare makesNarrowKey; ask before relying on it.");
        }

        return $this->guard->call($this->plugin, 'searchInterface.narrowKey', fn (): string|Refusal => $this->inner->narrowKey($firstKey), static fn (mixed $answer): bool => is_string($answer) && $answer !== '' && $answer !== $firstKey);
    }

    /**
     * Whether a listing is one the contract allows: documents held, no more than the limit, each after the
     * last.
     *
     * @param  array<mixed>  $answer  What the plugin answered.
     * @param  ?string  $after  The id it was to begin after.
     * @param  int  $limit  The most it was to answer.
     */
    private static function inOrder(array $answer, ?string $after, int $limit): bool
    {
        if (! array_is_list($answer) || count($answer) > $limit) {
            return false;
        }
        $last = $after;
        foreach ($answer as $held) {
            if (! $held instanceof SearchHeld || ($last !== null && strcmp($held->id, $last) <= 0)) {
                return false;
            }
            $last = $held->id;
        }

        return true;
    }

    /**
     * Whether answers to asks are ones the contract allows: one for each ask, in order, each found ask no
     * longer than its limit.
     *
     * @param  array<mixed>  $answer  What the plugin answered.
     * @param  list<SearchAsk>  $asks  The asks.
     */
    private static function answers(array $answer, array $asks): bool
    {
        if (! array_is_list($answer) || count($answer) !== count($asks)) {
            return false;
        }
        foreach ($answer as $index => $one) {
            if (! $one instanceof Refusal && ! ($one instanceof SearchFound && count($one->hits) <= $asks[$index]->limit)) {
                return false;
            }
        }

        return true;
    }
}
