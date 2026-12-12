<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\Search\SearchEngine;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Search\SearchConfigureResult;
use App\Support\Refusal;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchFound;
use App\Support\Search\SearchHeld;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchWriteResult;
use Psr\Log\LoggerInterface;

/**
 * The search engine as the core is handed it (docs/design.md ADM-13, D261, SEC-48): every call goes
 * through one guard, so a throw or an answer the interface does not allow is logged once as an error, by
 * the call's name and the throw's class alone, and answered as `unavailable`. How long a call may take is
 * the engine's own code's to hold: finding to the search's own limit, `searchFindSeconds`.
 *
 * Beyond the value objects' own rules, an answer is nonsense when a write names a document refused that
 * was not written, a listing holds more than asked or is not in the byte order of its ids after the one
 * given, a count is below nothing, a find answers another number of asks than it was given, or an ask
 * answers more documents than its limit. Nothing here can tell an id of another collection from one of its own: that is the
 * conformance suite's to hold.
 */
final readonly class GuardedSearchEngine implements SearchEngine
{
    /** What a person reads when the engine's answer could not be used. */
    public const string NOT_WORKING = 'Search is not working right now.';

    /**
     * @param  SearchEngine  $inner  The engine itself.
     * @param  LoggerInterface  $log  Where a call that failed is noted.
     */
    public function __construct(
        private SearchEngine $inner,
        private LoggerInterface $log,
    ) {}

    /**
     * Whether the engine inside is set up; it is asked nothing.
     */
    #[\Override]
    public function isSetUp(): bool
    {
        return $this->inner->isSetUp();
    }

    /**
     * Whether the engine answers, guarded.
     */
    #[\Override]
    public function checkAvailable(): true|Refusal
    {
        return $this->call('answers', fn (): true|Refusal => $this->inner->checkAvailable(), static fn (mixed $answer): bool => $answer === true);
    }

    /**
     * Fit a collection, guarded.
     *
     * @param  SearchCollection  $collection  The collection.
     */
    #[\Override]
    public function configure(SearchCollection $collection): SearchConfigureResult|Refusal
    {
        return $this->call('fit', fn (): SearchConfigureResult|Refusal => $this->inner->configure($collection), static fn (mixed $answer): bool => $answer instanceof SearchConfigureResult);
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
    public function write(SearchCollection $collection, array $documents): SearchWriteResult|Refusal
    {
        $ids = array_map(static fn (SearchDocument $document): string => $document->id, $documents);
        if (count($ids) !== count(array_unique($ids))) {
            throw new \InvalidArgumentException('A write gives each document once.');
        }

        return $this->call(
            'write',
            fn (): SearchWriteResult|Refusal => $this->inner->write($collection, $documents),
            static fn (mixed $answer): bool => $answer instanceof SearchWriteResult && array_diff(array_map(strval(...), array_keys($answer->refused)), $ids) === [],
        );
    }

    /**
     * Remove documents, guarded.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  list<string>  $ids  The ids.
     */
    #[\Override]
    public function delete(SearchCollection $collection, array $ids): true|Refusal
    {
        return $this->call('remove', fn (): true|Refusal => $this->inner->delete($collection, $ids), static fn (mixed $answer): bool => $answer === true);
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
    public function list(SearchCollection $collection, ?string $after, int $limit): array|Refusal
    {
        return $this->call(
            'held',
            fn (): array|Refusal => $this->inner->list($collection, $after, $limit),
            static fn (mixed $answer): bool => is_array($answer) && self::inOrder($answer, $after, $limit),
        );
    }

    /**
     * Count what a collection holds, guarded: a count below nothing is nonsense.
     *
     * @param  SearchCollection  $collection  The collection.
     */
    #[\Override]
    public function count(SearchCollection $collection): int|Refusal
    {
        return $this->call('size', fn (): int|Refusal => $this->inner->count($collection), static fn (mixed $answer): bool => is_int($answer) && $answer >= 0);
    }

    /**
     * Remove the collections no source declares, guarded: a count below nothing is nonsense.
     *
     * @param  list<string>  $kept  The names of the collections declared now.
     */
    #[\Override]
    public function deleteOthers(array $kept): int|Refusal
    {
        return $this->call('removeOthers', fn (): int|Refusal => $this->inner->deleteOthers($kept), static fn (mixed $answer): bool => is_int($answer) && $answer >= 0);
    }

    /**
     * Answer asks, guarded: one answer for each ask, each found ask no
     * longer than its limit.
     *
     * @param  list<SearchQuery>  $asks  The asks.
     * @return list<SearchFound|Refusal>|Refusal
     *
     * @throws \InvalidArgumentException When no ask is given, which no caller does.
     */
    #[\Override]
    public function search(array $asks): array|Refusal
    {
        if ($asks === []) {
            throw new \InvalidArgumentException('A find gives at least one ask.');
        }

        return $this->call(
            'find',
            fn (): array|Refusal => $this->inner->search($asks),
            static fn (mixed $answer): bool => is_array($answer) && self::fitsAsks($answer, $asks),
        );
    }

    /**
     * Whether a listing is one the interface allows: documents held, no more than the limit, each after the
     * last.
     *
     * @param  array<mixed>  $answer  What the engine answered.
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
     * Whether answers to asks are ones the interface allows: one for each ask, in order, each found ask no
     * longer than its limit.
     *
     * @param  array<mixed>  $answer  What the engine answered.
     * @param  list<SearchQuery>  $asks  The asks.
     */
    private static function fitsAsks(array $answer, array $asks): bool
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

    /**
     * Make one call of the engine: its answer where it is a refusal or one the interface allows, and
     * otherwise `unavailable`, with one error in the log that names the call and, for a throw, its class.
     *
     * @template T
     *
     * @param  string  $name  The call's name, for the log.
     * @param  \Closure(): T  $call  The call.
     * @param  \Closure(mixed): bool  $allowed  Whether an answer that is not a refusal is one the interface allows.
     * @return T|Refusal
     */
    private function call(string $name, \Closure $call, \Closure $allowed): mixed
    {
        try {
            $answer = $call();
        } catch (\Throwable $thrown) {
            $this->log->error('The search engine failed a call', ['call' => $name, 'thrown' => $thrown::class]);

            return self::notWorking("The search engine threw on {$name}.");
        }
        if (! $answer instanceof Refusal && ! $allowed($answer)) {
            $this->log->error('The search engine answered a call with something the interface does not allow', ['call' => $name]);

            return self::notWorking("The search engine answered {$name} with something the interface does not allow.");
        }

        return $answer;
    }

    /**
     * The refusal of a call whose answer could not be used.
     *
     * @param  string  $why  Why, for the developer.
     */
    private static function notWorking(string $why): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, self::NOT_WORKING, $why);
    }
}
