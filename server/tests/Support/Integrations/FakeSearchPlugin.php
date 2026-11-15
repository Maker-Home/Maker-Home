<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Capabilities\PluginFactReporter;
use App\Contracts\Capabilities\SearchAsk;
use App\Contracts\Capabilities\SearchCollection;
use App\Contracts\Capabilities\SearchDocument;
use App\Contracts\Capabilities\SearchFound;
use App\Contracts\Capabilities\SearchHeld;
use App\Contracts\Capabilities\SearchHit;
use App\Contracts\Capabilities\SearchInterface;
use App\Contracts\Capabilities\SearchWritten;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\SearchAbility;
use App\Enums\Integrations\SearchFitOutcome;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * A working search plugin in memory (docs/design.md INT-5, ADM-13), kept in a {@see FakeSearchEngine}: it
 * fits a collection to its fields, writes and removes documents, lists them in the byte order of their
 * ids, and finds a document whose searched fields hold every word typed, whole or as a word's beginning,
 * without regard to case, among those that meet every condition. It reports the words that matched, and
 * forgives no typing mistake. A document whose value is not of its field's type, or for a field the
 * collection does not declare, is refused and named.
 *
 * A word is a run of letters and digits; the words typed are matched as words and never read as anything
 * else, so a mark an engine reads as a filter is no more than a gap between words here.
 */
final readonly class FakeSearchPlugin implements PluginFactReporter, SearchInterface
{
    /** The abilities its manifest declares, so a test of the registry can place it. */
    public const array ABILITIES = [SearchAbility::ReportsMatches, SearchAbility::MakesNarrowKey];

    /**
     * @param  FakeSearchEngine  $engine  What it keeps; the container gives the one a test binds.
     */
    public function __construct(
        private FakeSearchEngine $engine,
    ) {}

    /**
     * The manifest of a fake search plugin, as a test places it in a plugin folder of its own.
     *
     * @param  string  $name  The plugin's name.
     * @return array<string, mixed>
     */
    public static function manifest(string $name): array
    {
        return [
            'name' => $name,
            'version' => '1.0.0',
            'capability' => 'searchInterface',
            'contractVersion' => SearchInterface::VERSION,
            'class' => self::class,
            'abilities' => array_map(static fn (SearchAbility $ability): string => $ability->value, self::ABILITIES),
            'settings' => [],
            'leastAuthority' => 'A key that may make, fill, search and remove its own collections.',
            'services' => [],
            'listensTo' => [],
            'local' => true,
        ];
    }

    /**
     * It passes while the engine is up.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        $this->engine->call();

        return new SelfTestOutcome(true, 'The fake search engine answered.');
    }

    /**
     * Fit a collection.
     *
     * @param  SearchCollection  $collection  The collection.
     */
    #[\Override]
    public function fit(SearchCollection $collection): SearchFitOutcome
    {
        $this->engine->call();

        return SearchFitOutcome::from($this->engine->fit($collection));
    }

    /**
     * Write documents, refusing each whose values are not of their fields' types.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  list<SearchDocument>  $documents  The documents.
     */
    #[\Override]
    public function write(SearchCollection $collection, array $documents): SearchWritten|Refusal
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

        return new SearchWritten($refused);
    }

    /**
     * Remove documents; an id not held is no failure.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  list<string>  $ids  The ids.
     */
    #[\Override]
    public function remove(SearchCollection $collection, array $ids): true|Refusal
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
    public function held(SearchCollection $collection, ?string $after, int $limit): array|Refusal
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
     * Answer each ask, alone.
     *
     * @param  list<SearchAsk>  $asks  The asks.
     * @return list<SearchFound|Refusal>
     */
    #[\Override]
    public function find(array $asks): array
    {
        $this->engine->call();

        return array_map($this->findOne(...), $asks);
    }

    /**
     * A narrow key made from the first, which holds nothing of it.
     *
     * @param  string  $firstKey  The first key.
     */
    #[\Override]
    public function narrowKey(#[\SensitiveParameter] string $firstKey): string
    {
        $this->engine->call();

        return 'fakeNarrow'.substr(hash('sha256', 'narrow'.$firstKey), 0, 24);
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
     * @param  SearchAsk  $ask  The ask.
     */
    private function findOne(SearchAsk $ask): SearchFound|Refusal
    {
        if (! $this->engine->fitted($ask->collection) || $this->engine->asksFail($ask->collection->name)) {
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
     * @param  SearchAsk  $ask  The ask.
     * @param  SearchDocument  $document  The document.
     */
    private static function meetsAll(SearchAsk $ask, SearchDocument $document): bool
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
     * @param  SearchAsk  $ask  The ask.
     * @param  SearchDocument  $document  The document.
     * @param  list<string>  $typed  The words typed.
     * @return array{0: int, 1: array<string, list<string>>}
     */
    private static function matching(SearchAsk $ask, SearchDocument $document, array $typed): array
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

    /**
     * It says one line of itself, as a plugin that declares it may.
     *
     * @return list<PluginFact>
     */
    #[\Override]
    public function facts(): array
    {
        return [new PluginFact('Kind', 'A fake search in memory')];
    }
}
