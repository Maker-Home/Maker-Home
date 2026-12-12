<?php

declare(strict_types=1);

namespace Tests\Support\Search;

use App\Contracts\Search\SearchEngine;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Search\SearchConfigureResult;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchFound;
use App\Support\Search\SearchHeld;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchWriteResult;

/**
 * A working search engine in memory (docs/design.md ADM-13), kept in a {@see FakeSearchEngineState}: it
 * fits a collection to its fields, writes and removes documents, lists them in the byte order of their
 * ids, counts them, and finds a document whose searched fields hold every word typed, whole or as a word's beginning,
 * without regard to case, among those that meet every condition. It reports the words that matched, and
 * forgives no typing mistake. A document whose value is not of its field's type, or for a field the
 * collection does not declare, is refused and named.
 *
 * A word is a run of letters and digits; the words typed are matched as words and never read as anything
 * else, so a mark an engine reads as a filter is no more than a gap between words here.
 */
final readonly class FakeSearchEngine implements SearchEngine
{
    /**
     * @param  FakeSearchEngineState  $engine  What it keeps; the container gives the one a test binds.
     */
    public function __construct(
        private FakeSearchEngineState $engine,
    ) {}

    /**
     * It is set up.
     */
    #[\Override]
    public function isSetUp(): true
    {
        return true;
    }

    /**
     * It answers while the engine is up.
     */
    #[\Override]
    public function checkAvailable(): true
    {
        $this->engine->call();

        return true;
    }

    /**
     * Fit a collection.
     *
     * @param  SearchCollection  $collection  The collection.
     */
    #[\Override]
    public function configure(SearchCollection $collection): SearchConfigureResult
    {
        $this->engine->call();

        return SearchConfigureResult::from($this->engine->fit($collection));
    }

    /**
     * Write documents, refusing each whose values are not of their fields' types.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  list<SearchDocument>  $documents  The documents.
     */
    #[\Override]
    public function write(SearchCollection $collection, array $documents): SearchWriteResult|Refusal
    {
        $this->engine->call();
        if (! $this->engine->fitted($collection)) {
            return self::notFitted();
        }
        $refused = [];
        foreach ($documents as $document) {
            $why = self::unfit($collection, $document);
            if ($why !== null) {
                $refused[$document->id] = $why;

                continue;
            }
            $this->engine->put($collection->name, $document);
        }

        return new SearchWriteResult($refused);
    }

    /**
     * Remove documents; an id not held is no failure.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  list<string>  $ids  The ids.
     */
    #[\Override]
    public function delete(SearchCollection $collection, array $ids): true|Refusal
    {
        $this->engine->call();
        if (! $this->engine->fitted($collection)) {
            return self::notFitted();
        }
        $this->engine->take($collection->name, $ids);

        return true;
    }

    /**
     * The documents held, in the byte order of their ids, a page at a time.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<SearchHeld>|Refusal
     */
    #[\Override]
    public function list(SearchCollection $collection, ?string $after, int $limit): array|Refusal
    {
        $this->engine->call();
        if (! $this->engine->fitted($collection)) {
            return self::notFitted();
        }
        $ids = array_map(strval(...), array_keys($this->engine->documents($collection->name)));
        usort($ids, strcmp(...));
        $held = [];
        foreach ($ids as $id) {
            if (($after === null || strcmp($id, $after) > 0) && count($held) < $limit) {
                $held[] = new SearchHeld($id, $this->engine->documents($collection->name)[$id]->digest());
            }
        }

        return $held;
    }

    /**
     * How many documents a collection holds.
     *
     * @param  SearchCollection  $collection  The collection.
     */
    #[\Override]
    public function count(SearchCollection $collection): int|Refusal
    {
        $this->engine->call();
        if (! $this->engine->fitted($collection)) {
            return self::notFitted();
        }

        return count($this->engine->documents($collection->name));
    }

    /**
     * Remove every collection but those named.
     *
     * @param  list<string>  $kept  The names of the collections declared now.
     */
    #[\Override]
    public function deleteOthers(array $kept): int
    {
        $this->engine->call();

        return $this->engine->removeOthers($kept);
    }

    /**
     * Answer each ask, alone.
     *
     * @param  list<SearchQuery>  $asks  The asks.
     * @return list<SearchFound|Refusal>
     */
    #[\Override]
    public function search(array $asks): array
    {
        $this->engine->call();

        return array_map($this->findOne(...), $asks);
    }

    /**
     * The words of a text: its runs of letters and digits, in lower case.
     *
     * @param  string  $text  The text.
     * @return list<string>
     */
    public static function wordsOf(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Answer one ask.
     *
     * @param  SearchQuery  $ask  The ask.
     */
    private function findOne(SearchQuery $ask): SearchFound|Refusal
    {
        if (! $this->engine->fitted($ask->collection) || $this->engine->asksFail($ask->collection->name, $ask->offset)) {
            return new Refusal(RefusalCode::Unavailable, 'That search could not be answered.', 'The fake engine answers no ask of a collection not fitted, or of one a test made fail.');
        }
        $typed = self::wordsOf($ask->words);
        $scored = [];
        foreach ($this->engine->documents($ask->collection->name) as $id => $document) {
            if ($typed === [] || ! self::meetsAll($ask, $document)) {
                continue;
            }
            [$score, $matched] = self::matching($ask, $document, $typed);
            if ($score > 0) {
                $scored[] = ['id' => (string) $id, 'score' => $score, 'matched' => $matched];
            }
        }
        usort($scored, static fn (array $one, array $other): int => [$other['score'], $one['id']] <=> [$one['score'], $other['id']]);
        $page = array_slice($scored, $ask->offset, $ask->limit);

        return new SearchFound(
            array_map(static fn (array $one): SearchHit => new SearchHit($one['id'], $one['matched']), $page),
            count($scored) > $ask->offset + $ask->limit,
        );
    }

    /**
     * Whether a document meets every condition of an ask.
     *
     * @param  SearchQuery  $ask  The ask.
     * @param  SearchDocument  $document  The document.
     */
    private static function meetsAll(SearchQuery $ask, SearchDocument $document): bool
    {
        foreach ($ask->conditions as $condition) {
            if (! $condition->metBy($document->fields[$condition->field] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * How well a document matches every word typed, and the words of each field that matched: no score
     * when some word typed is in no field asked.
     *
     * @param  SearchQuery  $ask  The ask.
     * @param  SearchDocument  $document  The document.
     * @param  list<string>  $typed  The words typed.
     * @return array{0: int, 1: array<string, list<string>>}
     */
    private static function matching(SearchQuery $ask, SearchDocument $document, array $typed): array
    {
        $score = 0;
        $matched = [];
        $found = array_fill_keys($typed, false);
        foreach ($ask->weights as $weight) {
            $value = $document->fields[$weight->field] ?? null;
            $texts = is_array($value) ? $value : (is_string($value) ? [$value] : []);
            foreach ($texts as $text) {
                foreach (self::wordsOf($text) as $word) {
                    foreach ($typed as $one) {
                        if (str_starts_with($word, $one)) {
                            $found[$one] = true;
                            $score += $weight->weight;
                            $matched[$weight->field][] = $word;
                        }
                    }
                }
            }
        }
        if (in_array(false, $found, true)) {
            return [0, []];
        }

        return [$score, array_map(static fn (array $words): array => array_values(array_unique($words)), $matched)];
    }

    /**
     * Why a document does not fit its collection; null when it does.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  SearchDocument  $document  The document.
     */
    private static function unfit(SearchCollection $collection, SearchDocument $document): ?string
    {
        foreach ($document->fields as $name => $value) {
            $field = $collection->field((string) $name);
            if ($field === null) {
                return "The collection declares no field {$name}.";
            }
            if (! $field->type->accepts($value)) {
                return "The field {$name} is {$field->type->value}.";
            }
        }

        return null;
    }

    /**
     * The refusal of a collection that is not fitted as declared.
     */
    private static function notFitted(): Refusal
    {
        $refusal = StandardRefusals::notFound();

        return new Refusal($refusal->code, 'That search collection is not set up.', 'The fake engine holds no collection of that name fitted to those fields.');
    }
}
